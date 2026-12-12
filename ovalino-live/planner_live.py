import asyncio
import json
import logging
import os
import tempfile
import threading
import time
from dataclasses import dataclass
from datetime import datetime, timezone
from typing import Any, Dict, Optional

import ijson
import yaml
from fastapi import FastAPI, Header, HTTPException, Request
from fastapi.middleware.gzip import GZipMiddleware
from pydantic import BaseModel

from timetable_engine import TimetableEngine

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
logger = logging.getLogger('ovalino-planner')

APP_DIR = os.path.dirname(os.path.abspath(__file__))
DEFAULT_CONFIG_PATH = os.path.join(APP_DIR, 'config.yaml')


class GeneralConfig(BaseModel):
    data_retention_seconds: int = 900
    snapshot_path: str = './ovalino_live_snapshot.json'
    timetable_snapshot_path: str = './timetable_snapshot.json.gz'
    timetable_database_path: str = './timetable_snapshot.sqlite3'
    max_timetable_compressed_bytes: int = 67108864
    max_timetable_uncompressed_bytes: int = 134217728


class PlannerConfig(BaseModel):
    listen_host: str = '127.0.0.1'
    listen_port: int = 8001
    delay_refresh_seconds: float = 2.0


class WordPressConfig(BaseModel):
    push_token: str = ''


class Config(BaseModel):
    general: GeneralConfig
    planner: PlannerConfig = PlannerConfig()
    wordpress: WordPressConfig = WordPressConfig()


@dataclass(frozen=True, slots=True)
class RealtimeDelay:
    delay_seconds: int
    is_cancelled: bool


def load_config(path: str = DEFAULT_CONFIG_PATH) -> Config:
    if not os.path.exists(path):
        raise FileNotFoundError(f'Config bestand niet gevonden: {path}')
    with open(path, 'r', encoding='utf-8') as config_file:
        return Config(**yaml.safe_load(config_file))


class RealtimeDelayStore:
    def __init__(self, snapshot_path: str, retention_seconds: int):
        self.snapshot_path = snapshot_path
        self.retention_seconds = retention_seconds
        self._records: Dict[str, RealtimeDelay] = {}
        self._modified_ns: Optional[int] = None

    @staticmethod
    def _make_key(journey_ref: str, stop_code: str) -> str:
        return f'{journey_ref}::{stop_code}'

    def _read_snapshot(self, path: str, cutoff: float):
        updated_records: Dict[str, RealtimeDelay] = {}
        with open(path, 'rb') as snapshot_file:
            events = iter(ijson.parse(snapshot_file))
            first_event = next(events, None)
            if first_event is None or first_event[:2] != ('', 'start_array'):
                raise ValueError('Realtime snapshot moet een JSON-lijst zijn')
            for record in ijson.items(events, 'item'):
                if not isinstance(record, dict):
                    continue
                journey_ref = str(record.get('journey_ref', ''))
                stop_code = str(record.get('stop_code', ''))
                if not journey_ref or not stop_code:
                    continue
                try:
                    updated_at = datetime.fromisoformat(str(record.get('updated_at', ''))).timestamp()
                except (TypeError, ValueError):
                    continue
                if self.retention_seconds > 0 and updated_at < cutoff:
                    continue
                try:
                    updated_records[self._make_key(journey_ref, stop_code)] = RealtimeDelay(
                        delay_seconds=int(record.get('delay_seconds', 0)),
                        is_cancelled=bool(record.get('is_cancelled', False)),
                    )
                except (TypeError, ValueError):
                    continue
        return updated_records

    async def refresh_if_changed(self):
        try:
            modified_ns = os.stat(self.snapshot_path).st_mtime_ns
        except FileNotFoundError:
            self._records = {}
            self._modified_ns = None
            return

        if modified_ns == self._modified_ns:
            return

        cutoff = datetime.now(timezone.utc).timestamp() - self.retention_seconds
        updated_records = await asyncio.to_thread(self._read_snapshot, self.snapshot_path, cutoff)
        self._records = updated_records
        self._modified_ns = modified_ns
        logger.info('Realtime snapshot vernieuwd: %d records', len(updated_records))

    def get_record(self, journey_ref: str, stop_code: str):
        return self._records.get(self._make_key(journey_ref, stop_code))


app = FastAPI(title='Ovalino Planner', version='0.1.0')
app.add_middleware(GZipMiddleware, minimum_size=500)
config: Optional[Config] = None
timetable_engine: Optional[TimetableEngine] = None
delay_store: Optional[RealtimeDelayStore] = None
timetable_sync_lock = asyncio.Lock()
timetable_operation_lock = threading.Lock()
timetable_rebuild_active = False
delay_refresh_task: Optional[asyncio.Task] = None


def process_memory_bytes() -> Dict[str, Optional[int]]:
    values: Dict[str, Optional[int]] = {'rss_bytes': None, 'peak_rss_bytes': None}
    try:
        with open('/proc/self/status', 'r', encoding='ascii') as status_file:
            for line in status_file:
                key, _, value = line.partition(':')
                if key in ('VmRSS', 'VmHWM'):
                    values[
                        'rss_bytes' if key == 'VmRSS' else 'peak_rss_bytes'
                    ] = int(value.strip().split()[0]) * 1024
    except OSError:
        pass
    return values


def timetable_database_size_bytes() -> Optional[int]:
    if not timetable_engine or not os.path.exists(timetable_engine.database_path):
        return None
    return os.path.getsize(timetable_engine.database_path)


def check_auth(authorization: Optional[str] = None):
    if not config or not config.wordpress.push_token:
        return
    expected = f'Bearer {config.wordpress.push_token.strip()}'
    if not authorization or authorization.strip() != expected:
        raise HTTPException(status_code=401, detail='Niet geautoriseerd: ongeldige Bearer token')


async def _refresh_delay_snapshot_loop():
    while True:
        if delay_store:
            try:
                await delay_store.refresh_if_changed()
            except (OSError, ValueError, json.JSONDecodeError, ijson.JSONError):
                logger.exception('Realtime snapshot kon niet worden ververst')
        await asyncio.sleep(config.planner.delay_refresh_seconds if config else 2.0)


@app.on_event('startup')
async def startup_event():
    global config, timetable_engine, delay_store, delay_refresh_task
    config = load_config()
    snapshot_path = config.general.timetable_snapshot_path
    if not os.path.isabs(snapshot_path):
        snapshot_path = os.path.join(APP_DIR, snapshot_path)
    timetable_engine = TimetableEngine(
        snapshot_path=snapshot_path,
        database_path=(
            config.general.timetable_database_path
            if os.path.isabs(config.general.timetable_database_path)
            else os.path.join(APP_DIR, config.general.timetable_database_path)
        ),
        max_compressed_bytes=config.general.max_timetable_compressed_bytes,
        max_uncompressed_bytes=config.general.max_timetable_uncompressed_bytes,
    )
    timetable_engine.load_snapshot()

    delay_snapshot_path = config.general.snapshot_path
    if not os.path.isabs(delay_snapshot_path):
        delay_snapshot_path = os.path.join(APP_DIR, delay_snapshot_path)
    delay_store = RealtimeDelayStore(
        delay_snapshot_path,
        config.general.data_retention_seconds,
    )
    await delay_store.refresh_if_changed()
    delay_refresh_task = asyncio.create_task(_refresh_delay_snapshot_loop())
    logger.info('Ovalino Planner gestart')


@app.on_event('shutdown')
async def shutdown_event():
    global delay_refresh_task
    if delay_refresh_task:
        delay_refresh_task.cancel()
        await asyncio.gather(delay_refresh_task, return_exceptions=True)
    if timetable_engine:
        timetable_engine.close()


@app.get('/api/health')
async def health():
    return {
        'status': 'ok',
        'time': datetime.now(timezone.utc).isoformat(),
        'memory': process_memory_bytes(),
    }


async def _save_timetable_in_thread(engine: TimetableEngine, path: str) -> bool:
    save_task = asyncio.create_task(asyncio.to_thread(_save_timetable_locked, engine, path))
    try:
        return await asyncio.shield(save_task)
    except asyncio.CancelledError:
        try:
            await asyncio.shield(save_task)
        except Exception:
            logger.exception('Dienstregeling-sync mislukte nadat het verzoek werd afgebroken')
        raise


def _save_timetable_locked(engine: TimetableEngine, path: str) -> bool:
    with timetable_operation_lock:
        return engine.save_snapshot_from_file(path)


def _plan_journey_locked(
    from_mode: str,
    from_ref: str,
    to_mode: str,
    to_ref: str,
    after_timestamp: int,
    limit: int,
    min_transfer_seconds: int,
    max_transfers: int,
    delay_store: Any,
):
    with timetable_operation_lock:
        if not timetable_engine:
            raise RuntimeError('Timetable engine niet beschikbaar')
        return timetable_engine.plan_journey(
            from_mode=from_mode,
            from_ref=from_ref,
            to_mode=to_mode,
            to_ref=to_ref,
            after_timestamp=after_timestamp,
            limit=limit,
            min_transfer_seconds=min_transfer_seconds,
            max_transfers=max_transfers,
            delay_store=delay_store,
        )


@app.post('/api/v1/sync/timetable')
@app.post('/api/sync/timetable')
async def sync_timetable(request: Request, authorization: Optional[str] = Header(None)):
    global timetable_rebuild_active
    check_auth(authorization)
    engine = timetable_engine
    if not engine or not config:
        raise HTTPException(status_code=503, detail='Timetable engine niet beschikbaar')

    max_upload_bytes = config.general.max_timetable_compressed_bytes
    content_length = request.headers.get('content-length')
    if content_length:
        try:
            if int(content_length) > max_upload_bytes:
                raise HTTPException(status_code=413, detail='Gecomprimeerde dienstregeling is te groot')
        except ValueError:
            raise HTTPException(status_code=400, detail='Ongeldige Content-Length')

    if timetable_sync_lock.locked():
        raise HTTPException(status_code=409, detail='Dienstregeling-sync is al bezig')

    async with timetable_sync_lock:
        temp_path = None
        try:
            with tempfile.NamedTemporaryFile(
                prefix='ovalino-timetable-',
                suffix='.gz',
                delete=False,
            ) as temp_file:
                temp_path = temp_file.name
                uploaded_bytes = 0
                async for chunk in request.stream():
                    uploaded_bytes += len(chunk)
                    if uploaded_bytes > max_upload_bytes:
                        raise HTTPException(status_code=413, detail='Gecomprimeerde dienstregeling is te groot')
                    temp_file.write(chunk)

            if uploaded_bytes == 0:
                raise HTTPException(status_code=400, detail='Lege payload ontvangen')

            logger.info(
                'Dienstregeling-sync gestart: compressed=%d bytes, memory=%s',
                uploaded_bytes,
                process_memory_bytes(),
            )
            start_t = asyncio.get_running_loop().time()
            timetable_rebuild_active = True
            try:
                success = await _save_timetable_in_thread(engine, temp_path)
            finally:
                timetable_rebuild_active = False
            if not success:
                raise HTTPException(status_code=422, detail='Kon dienstregeling niet verwerken of opslaan')

            duration = round(asyncio.get_running_loop().time() - start_t, 2)
            memory = process_memory_bytes()
            logger.info(
                'Dienstregeling-sync voltooid in %.2fs: compressed=%d bytes, '
                'uncompressed=%d bytes, memory=%s',
                duration,
                uploaded_bytes,
                engine.uncompressed_size_bytes,
                memory,
            )
            return {
                'status': 'ok',
                'message': 'Dienstregeling succesvol gesynchroniseerd en geïndexeerd',
                'stats': engine.stats,
                'loaded_at': engine.loaded_at,
                'compressed_size_bytes': uploaded_bytes,
                'uncompressed_size_bytes': engine.uncompressed_size_bytes,
                'database_size_bytes': timetable_database_size_bytes(),
                'duration_seconds': duration,
                'memory': memory,
            }
        finally:
            if temp_path and os.path.exists(temp_path):
                os.unlink(temp_path)


@app.get('/api/v1/sync/status')
@app.get('/api/sync/status')
async def sync_status():
    if not timetable_engine:
        return {'status': 'uninitialized'}
    if timetable_rebuild_active:
        return {
            'status': 'syncing',
            'loaded_at': timetable_engine.loaded_at,
            'database_size_bytes': timetable_database_size_bytes(),
            'memory': process_memory_bytes(),
        }
    return {
        'status': 'ok' if timetable_engine.is_ready() else 'empty',
        'loaded_at': timetable_engine.loaded_at,
        'stats': timetable_engine.stats,
        'database_size_bytes': timetable_database_size_bytes(),
        'memory': process_memory_bytes(),
    }


@app.get('/api/v1/plan')
@app.get('/api/plan')
async def plan_journey_endpoint(
    from_mode: str = 'bus',
    from_ref: str = '',
    to_mode: str = 'bus',
    to_ref: str = '',
    after: Optional[int] = None,
    limit: int = 4,
    min_transfer: int = 240,
    max_transfers: int = 3,
    authorization: Optional[str] = Header(None),
):
    check_auth(authorization)
    if timetable_rebuild_active:
        raise HTTPException(status_code=503, detail='Dienstregeling wordt vernieuwd; probeer het straks opnieuw')
    if not timetable_engine or not timetable_engine.is_ready():
        raise HTTPException(status_code=503, detail='Dienstregeling nog niet geladen op VPS')
    if not from_ref or not to_ref:
        raise HTTPException(status_code=400, detail='from_ref en to_ref zijn verplicht')
    if after is None:
        after = int(datetime.now(timezone.utc).timestamp())

    limit = max(1, min(15, limit))
    min_transfer = max(60, min(1800, min_transfer))
    max_transfers = max(0, min(5, max_transfers))
    start = time.perf_counter()
    itineraries = await asyncio.to_thread(
        _plan_journey_locked,
        from_mode=from_mode,
        from_ref=from_ref,
        to_mode=to_mode,
        to_ref=to_ref,
        after_timestamp=after,
        limit=limit,
        min_transfer_seconds=min_transfer,
        max_transfers=max_transfers,
        delay_store=delay_store,
    )
    duration = round(time.perf_counter() - start, 3)
    logger.info('Route gepland in %.3fs: %s -> %s (%d resultaten)', duration, from_ref, to_ref, len(itineraries))
    return {
        'status': 'ok',
        'engine': 'vps_fast_raptor',
        'count': len(itineraries),
        'itineraries': itineraries,
        'duration_seconds': duration,
    }


def main():
    import uvicorn
    cfg = load_config()
    uvicorn.run(
        'planner_live:app',
        host=cfg.planner.listen_host,
        port=cfg.planner.listen_port,
        log_level='info',
    )


if __name__ == '__main__':
    main()
