"""
Ovalino Live - Timetable & Fast Journey Planning Engine
SQLite-backed multi-modal routing engine for Dutch public transit (Bus, Train, Ferry).
Integrates static timetables with live delays from DelayStore.
"""

import gzip
import json
import logging
import math
import os
import sqlite3
import shutil
import tempfile
import threading
import time
from collections import OrderedDict
from datetime import datetime, timezone, timedelta
from typing import Any, Dict, List, Optional, Set, Tuple
from zoneinfo import ZoneInfo

import ijson
from ijson.common import ObjectBuilder

logger = logging.getLogger('ovalino-live.timetable')

SQLITE_SCHEMA_VERSION = '1'
SQLITE_CACHE_KIB = 8192
PATTERN_CACHE_LIMIT = 128
STOP_PATTERN_CACHE_LIMIT = 512
STATION_HUB_CACHE_LIMIT = 512
TRAIN_PAIR_CACHE_LIMIT = 128
REALTIME_DEPARTURE_LOOKBACK_SECONDS = 3600

try:
    from zoneinfo import ZoneInfo
    AMS_TZ = ZoneInfo('Europe/Amsterdam')
except Exception:
    AMS_TZ = timezone(timedelta(hours=2))


def distance_meters(lat1: float, lon1: float, lat2: float, lon2: float) -> float:
    """Haversine distance in meters between two coordinates."""
    r = 6371000.0
    phi1 = math.radians(lat1)
    phi2 = math.radians(lat2)
    delta_phi = math.radians(lat2 - lat1)
    delta_lambda = math.radians(lon2 - lon1)
    a = math.sin(delta_phi / 2.0) ** 2 + math.cos(phi1) * math.cos(phi2) * math.sin(delta_lambda / 2.0) ** 2
    c = 2.0 * math.atan2(math.sqrt(a), math.sqrt(1.0 - a))
    return r * c


class _SqliteTransferMap:
    def __init__(self, connection: sqlite3.Connection):
        self._connection = connection

    def __contains__(self, key: str) -> bool:
        return self._connection.execute(
            'SELECT 1 FROM transfer_map WHERE map_key = ?',
            (key,),
        ).fetchone() is not None

    def get(self, key: str, default=None):
        row = self._connection.execute(
            'SELECT neighbors_json FROM transfer_map WHERE map_key = ?',
            (key,),
        ).fetchone()
        return json.loads(row[0]) if row else default

    def items(self):
        cursor = self._connection.execute(
            'SELECT map_key, neighbors_json FROM transfer_map ORDER BY map_key'
        )
        for key, neighbors_json in cursor:
            yield key, json.loads(neighbors_json)


class _SqliteEntityMap:
    def __init__(self, connection: sqlite3.Connection, table: str, key_column: str):
        self._connection = connection
        self._table = table
        self._key_column = key_column

    def __bool__(self) -> bool:
        return self._connection.execute(
            f'SELECT 1 FROM {self._table} LIMIT 1'
        ).fetchone() is not None

    def get(self, key: str, default=None):
        row = self._connection.execute(
            f'SELECT data_json FROM {self._table} WHERE {self._key_column} = ?',
            (key,),
        ).fetchone()
        return json.loads(row[0]) if row else default


class TimetableEngine:
    def __init__(
        self,
        snapshot_path: str = './timetable_snapshot.json.gz',
        database_path: Optional[str] = None,
        max_compressed_bytes: int = 64 * 1024 * 1024,
        max_uncompressed_bytes: int = 128 * 1024 * 1024,
    ):
        self.snapshot_path = snapshot_path
        self.database_path = database_path or self._default_database_path(snapshot_path)
        self.max_compressed_bytes = max_compressed_bytes
        self.max_uncompressed_bytes = max_uncompressed_bytes
        self.uncompressed_size_bytes = 0
        self.loaded_at: Optional[str] = None
        self.stats: Dict[str, Any] = {}
        self._connection: Optional[sqlite3.Connection] = None
        self._connection_lock = threading.RLock()
        self._pattern_cache = OrderedDict()
        self._stop_pattern_cache = OrderedDict()
        self._station_hub_cache = OrderedDict()
        self._train_pair_cache = OrderedDict()

        # Static Entities
        self.train_dataset_from: str = datetime.now(AMS_TZ).strftime('%Y-%m-%d')
        self.train_stations: Dict[str, Dict[str, Any]] = {}
        self.train_directions: Dict[str, Dict[str, Any]] = {}
        self.train_footnotes: Dict[str, str] = {}  # footnote_ref -> run_bits

        self.bus_stopplaces: Any = {}
        self.bus_lines: Dict[str, Dict[str, Any]] = {}
        self.bus_availability: Dict[str, Dict[str, Any]] = {}

        self.transfer_map: Any = {}
        self.station_to_bus: Dict[str, List[Dict[str, Any]]] = {}
        self.bus_to_station: Dict[str, List[Dict[str, Any]]] = {}

    @staticmethod
    def _default_database_path(snapshot_path: str) -> str:
        if snapshot_path.endswith('.json.gz'):
            return snapshot_path[:-8] + '.sqlite3'
        return snapshot_path + '.sqlite3'

    def is_ready(self) -> bool:
        return bool(self.train_stations or self.bus_stopplaces)

    def close(self):
        with self._connection_lock:
            if self._connection:
                self._connection.close()
                self._connection = None

    def _measure_payload(self, path: str) -> int:
        compressed_size = os.path.getsize(path)
        if compressed_size > self.max_compressed_bytes:
            raise ValueError(
                f'Timetable is {compressed_size} bytes; compressed limit is '
                f'{self.max_compressed_bytes} bytes'
            )

        uncompressed_size = 0
        if path.endswith('.gz'):
            with gzip.open(path, 'rb') as source:
                while True:
                    chunk = source.read(1024 * 1024)
                    if not chunk:
                        break
                    uncompressed_size += len(chunk)
                    if uncompressed_size > self.max_uncompressed_bytes:
                        raise ValueError(
                            f'Timetable exceeds uncompressed limit of '
                            f'{self.max_uncompressed_bytes} bytes'
                        )
        else:
            uncompressed_size = compressed_size
            if uncompressed_size > self.max_uncompressed_bytes:
                raise ValueError(
                    f'Timetable exceeds uncompressed limit of '
                    f'{self.max_uncompressed_bytes} bytes'
                )

        return uncompressed_size

    @staticmethod
    def _connect(path: str) -> sqlite3.Connection:
        connection = sqlite3.connect(path, check_same_thread=False)
        connection.execute(f'PRAGMA cache_size = -{SQLITE_CACHE_KIB}')
        connection.execute('PRAGMA mmap_size = 0')
        connection.execute('PRAGMA temp_store = FILE')
        connection.execute('PRAGMA threads = 1')
        connection.row_factory = sqlite3.Row
        return connection

    @staticmethod
    def _create_schema(connection: sqlite3.Connection):
        connection.executescript('''
            CREATE TABLE metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE train_stations (code TEXT PRIMARY KEY, data_json TEXT NOT NULL);
            CREATE TABLE train_directions (ref TEXT PRIMARY KEY, data_json TEXT NOT NULL);
            CREATE TABLE train_footnotes (ref TEXT PRIMARY KEY, bits TEXT NOT NULL);
            CREATE TABLE train_journeys (
                ref TEXT PRIMARY KEY,
                direction_ref TEXT NOT NULL,
                footnote_ref TEXT NOT NULL,
                attributes TEXT NOT NULL
            );
            CREATE TABLE train_stops (
                journey_ref TEXT NOT NULL,
                stop_order INTEGER NOT NULL,
                station_code TEXT NOT NULL,
                arrival_seconds INTEGER NOT NULL,
                departure_seconds INTEGER NOT NULL,
                platform TEXT NOT NULL
            );
            CREATE TABLE bus_stopplaces (
                code TEXT PRIMARY KEY,
                data_json TEXT NOT NULL,
                latitude REAL NOT NULL,
                longitude REAL NOT NULL,
                name TEXT NOT NULL,
                town TEXT NOT NULL
            );
            CREATE TABLE bus_lines (ref TEXT PRIMARY KEY, data_json TEXT NOT NULL);
            CREATE TABLE bus_availability (ref TEXT PRIMARY KEY, data_json TEXT NOT NULL);
            CREATE TABLE bus_patterns (
                pattern_ref TEXT NOT NULL,
                time_demand_type_ref TEXT NOT NULL,
                line_ref TEXT NOT NULL,
                direction_type TEXT NOT NULL,
                PRIMARY KEY (pattern_ref, time_demand_type_ref)
            );
            CREATE TABLE bus_pattern_stops (
                pattern_ref TEXT NOT NULL,
                time_demand_type_ref TEXT NOT NULL,
                stop_order INTEGER NOT NULL,
                stopplace_code TEXT NOT NULL,
                offset_seconds INTEGER NOT NULL,
                for_boarding INTEGER NOT NULL,
                for_alighting INTEGER NOT NULL
            );
            CREATE TABLE bus_journeys (
                ref TEXT NOT NULL,
                journey_number TEXT NOT NULL,
                pattern_ref TEXT NOT NULL,
                time_demand_type_ref TEXT NOT NULL,
                availability_ref TEXT NOT NULL,
                departure_seconds INTEGER NOT NULL
            );
            CREATE TABLE transfer_map (map_key TEXT PRIMARY KEY, neighbors_json TEXT NOT NULL);
        ''')
        connection.execute('PRAGMA journal_mode = DELETE')
        connection.execute('PRAGMA synchronous = OFF')
        connection.execute('PRAGMA temp_store = FILE')

    @staticmethod
    def _json(value: Any) -> str:
        return json.dumps(value, ensure_ascii=False, separators=(',', ':'))

    @staticmethod
    def _coordinate(value: Any) -> float:
        try:
            coordinate = float(value or 0)
        except (TypeError, ValueError):
            return 0.0
        return coordinate if math.isfinite(coordinate) else 0.0

    @classmethod
    def _insert_item(cls, connection: sqlite3.Connection, prefix: str, item: Any):
        if prefix == 'train.stations':
            connection.execute(
                'INSERT INTO train_stations VALUES (?, ?)',
                (str(item.get('code', '')), cls._json(item)),
            )
        elif prefix == 'train.directions':
            connection.execute(
                'INSERT INTO train_directions VALUES (?, ?)',
                (str(item.get('ref', '')), cls._json(item)),
            )
        elif prefix == 'train.footnotes':
            connection.execute(
                'INSERT INTO train_footnotes VALUES (?, ?)',
                (str(item.get('ref', '')), str(item.get('bits', ''))),
            )
        elif prefix == 'train.journeys':
            journey_ref = str(item.get('ref', ''))
            connection.execute(
                'INSERT INTO train_journeys VALUES (?, ?, ?, ?)',
                (
                    journey_ref,
                    str(item.get('dir', '')),
                    str(item.get('fn', '')),
                    str(item.get('attr', '')),
                ),
            )
            connection.executemany(
                'INSERT INTO train_stops VALUES (?, ?, ?, ?, ?, ?)',
                [
                    (
                        journey_ref,
                        int(stop.get('ord', 0)),
                        str(stop.get('st', '')),
                        int(stop.get('arr', 0)),
                        int(stop.get('dep', 0)),
                        str(stop.get('plat', '')),
                    )
                    for stop in item.get('stops', [])
                ],
            )
        elif prefix == 'bus.stopplaces':
            connection.execute(
                'INSERT INTO bus_stopplaces VALUES (?, ?, ?, ?, ?, ?)',
                (
                    str(item.get('code', '')),
                    cls._json(item),
                    cls._coordinate(item.get('lat', 0)),
                    cls._coordinate(item.get('lon', 0)),
                    str(item.get('name', '')),
                    str(item.get('town', '')),
                ),
            )
        elif prefix == 'bus.lines':
            connection.execute(
                'INSERT INTO bus_lines VALUES (?, ?)',
                (str(item.get('ref', '')), cls._json(item)),
            )
        elif prefix == 'bus.availability':
            connection.execute(
                'INSERT INTO bus_availability VALUES (?, ?)',
                (str(item.get('ref', '')), cls._json(item)),
            )
        elif prefix == 'bus.patterns':
            pattern_ref = str(item.get('p_ref', ''))
            demand_ref = str(item.get('t_ref', ''))
            connection.execute(
                'INSERT INTO bus_patterns VALUES (?, ?, ?, ?)',
                (
                    pattern_ref,
                    demand_ref,
                    str(item.get('line', '')),
                    str(item.get('dir', '1')),
                ),
            )
            connection.executemany(
                'INSERT INTO bus_pattern_stops VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    (
                        pattern_ref,
                        demand_ref,
                        int(stop.get('ord', 0)),
                        str(stop.get('sp', '')),
                        int(stop.get('sec', 0)),
                        int(stop.get('b', 1)),
                        int(stop.get('a', 1)),
                    )
                    for stop in item.get('stops', [])
                ],
            )
        elif prefix == 'bus.journeys':
            connection.execute(
                'INSERT INTO bus_journeys VALUES (?, ?, ?, ?, ?, ?)',
                (
                    str(item.get('ref', '')),
                    str(item.get('num', '')),
                    str(item.get('p_ref', '')),
                    str(item.get('t_ref', '')),
                    str(item.get('avail', '')),
                    int(item.get('dep', 0)),
                ),
            )

    @staticmethod
    def _iter_payload_items(path: str):
        array_prefixes = {
            'train.stations.item': 'train.stations',
            'train.directions.item': 'train.directions',
            'train.footnotes.item': 'train.footnotes',
            'train.journeys.item': 'train.journeys',
            'bus.stopplaces.item': 'bus.stopplaces',
            'bus.lines.item': 'bus.lines',
            'bus.availability.item': 'bus.availability',
            'bus.patterns.item': 'bus.patterns',
            'bus.journeys.item': 'bus.journeys',
        }
        open_payload = gzip.open if path.endswith('.gz') else open
        with open_payload(path, 'rb') as source:
            events = iter(ijson.parse(source, use_float=True))
            for prefix, event, value in events:
                root_prefix = array_prefixes.get(prefix)
                is_transfer_entry = prefix.startswith('transfer_map.') and event == 'start_array'
                is_stats = prefix == 'stats' and event == 'start_map'
                if not root_prefix and not is_transfer_entry and not is_stats:
                    if prefix == 'train.dataset_from' and event in ('string', 'null'):
                        yield 'metadata.dataset_from', value or ''
                    continue

                if event not in ('start_map', 'start_array'):
                    if root_prefix:
                        yield root_prefix, value
                    continue

                builder = ObjectBuilder()
                builder.event(event, value)
                depth = 1
                while depth:
                    _, child_event, child_value = next(events)
                    builder.event(child_event, child_value)
                    if child_event in ('start_map', 'start_array'):
                        depth += 1
                    elif child_event in ('end_map', 'end_array'):
                        depth -= 1

                if root_prefix:
                    yield root_prefix, builder.value
                elif is_transfer_entry:
                    yield 'transfer_map', (prefix[len('transfer_map.'):], builder.value)
                else:
                    yield 'metadata.stats', builder.value

    @staticmethod
    def _create_indices(connection: sqlite3.Connection):
        connection.executescript('''
            CREATE INDEX train_stops_from_departure
                ON train_stops(station_code, departure_seconds, journey_ref, stop_order);
            CREATE INDEX train_stops_journey_order
                ON train_stops(journey_ref, stop_order, station_code);
            CREATE INDEX bus_pattern_stops_by_stop
                ON bus_pattern_stops(stopplace_code, pattern_ref, time_demand_type_ref, stop_order);
            CREATE INDEX bus_stopplaces_coordinates
                ON bus_stopplaces(latitude, longitude);
            CREATE INDEX bus_pattern_stops_by_pattern
                ON bus_pattern_stops(pattern_ref, time_demand_type_ref, stop_order);
            CREATE INDEX bus_journeys_by_pattern_departure
                ON bus_journeys(pattern_ref, time_demand_type_ref, departure_seconds);
        ''')

    @classmethod
    def _build_database_from_payload(cls, connection: sqlite3.Connection, data: Dict[str, Any]):
        cls._create_schema(connection)
        for key, value in (
            ('dataset_from', data.get('train', {}).get('dataset_from', '')),
            ('stats', data.get('stats', {})),
            ('loaded_at', datetime.now(timezone.utc).isoformat()),
        ):
            connection.execute('INSERT INTO metadata VALUES (?, ?)', (key, cls._json(value)))

        for category in ('stations', 'directions', 'footnotes', 'journeys'):
            for item in data.get('train', {}).get(category, []):
                cls._insert_item(connection, 'train.' + category, item)
        for category in ('stopplaces', 'lines', 'availability', 'patterns', 'journeys'):
            for item in data.get('bus', {}).get(category, []):
                cls._insert_item(connection, 'bus.' + category, item)
        for key, neighbors in data.get('transfer_map', {}).items():
            connection.execute(
                'INSERT INTO transfer_map VALUES (?, ?)',
                (str(key), cls._json(neighbors)),
            )
        cls._create_indices(connection)
        connection.commit()

    def _build_database_from_file(self, source_path: str, database_path: str) -> int:
        uncompressed_size = self._measure_payload(source_path)
        connection = self._connect(database_path)
        try:
            self._create_schema(connection)
            stats: Dict[str, Any] = {}
            dataset_from = ''
            for prefix, item in self._iter_payload_items(source_path):
                if prefix.startswith('metadata.'):
                    if prefix == 'metadata.stats':
                        stats = item if isinstance(item, dict) else {}
                    elif prefix == 'metadata.dataset_from':
                        dataset_from = str(item)
                elif prefix == 'transfer_map':
                    key, neighbors = item
                    connection.execute(
                        'INSERT INTO transfer_map VALUES (?, ?)',
                        (key, self._json(neighbors)),
                    )
                else:
                    self._insert_item(connection, prefix, item)

            for key, value in (
                ('dataset_from', dataset_from),
                ('stats', stats),
                ('loaded_at', datetime.now(timezone.utc).isoformat()),
                ('uncompressed_size_bytes', uncompressed_size),
                ('schema_version', SQLITE_SCHEMA_VERSION),
            ):
                connection.execute(
                    'INSERT OR REPLACE INTO metadata VALUES (?, ?)',
                    (key, self._json(value)),
                )
            self._create_indices(connection)
            connection.commit()
        except Exception:
            connection.close()
            raise
        connection.close()
        return uncompressed_size

    @classmethod
    def _record_snapshot_source(cls, database_path: str, snapshot_path: str):
        snapshot_stat = os.stat(snapshot_path)
        connection = sqlite3.connect(database_path)
        try:
            connection.executemany(
                'INSERT OR REPLACE INTO metadata VALUES (?, ?)',
                (
                    ('source_size', cls._json(snapshot_stat.st_size)),
                    ('source_mtime_ns', cls._json(snapshot_stat.st_mtime_ns)),
                ),
            )
            connection.commit()
        finally:
            connection.close()

    @staticmethod
    def _database_matches_snapshot(database_path: str, snapshot_path: str) -> bool:
        try:
            snapshot_stat = os.stat(snapshot_path)
            connection = sqlite3.connect(database_path)
            try:
                metadata = dict(connection.execute(
                    "SELECT key, value FROM metadata WHERE key IN "
                    "('source_size', 'source_mtime_ns', 'schema_version')"
                ))
            finally:
                connection.close()
            return (
                json.loads(metadata['schema_version']) == SQLITE_SCHEMA_VERSION
                and json.loads(metadata['source_size']) == snapshot_stat.st_size
                and json.loads(metadata['source_mtime_ns']) == snapshot_stat.st_mtime_ns
            )
        except (OSError, sqlite3.Error, KeyError, ValueError, TypeError):
            return False

    def _load_database(self, database_path: Optional[str] = None):
        database_path = database_path or self.database_path
        with self._connection_lock:
            if self._connection:
                self._connection.close()
            self._connection = self._connect(database_path)
            connection = self._connection

            metadata = {
                row['key']: json.loads(row['value'])
                for row in connection.execute('SELECT key, value FROM metadata')
            }
            if metadata.get('schema_version') != SQLITE_SCHEMA_VERSION:
                raise ValueError('SQLite-dienstregeling heeft een niet-ondersteunde schemaversie')

            self.train_dataset_from = metadata.get('dataset_from') or datetime.now(AMS_TZ).strftime('%Y-%m-%d')
            self.loaded_at = metadata.get('loaded_at')
            self.stats = metadata.get('stats') or {}
            self.uncompressed_size_bytes = int(metadata.get('uncompressed_size_bytes', 0))
            self.train_stations = {
                row['code']: json.loads(row['data_json'])
                for row in connection.execute('SELECT code, data_json FROM train_stations')
            }
            self.train_directions = {
                row['ref']: json.loads(row['data_json'])
                for row in connection.execute('SELECT ref, data_json FROM train_directions')
            }
            self.train_footnotes = {
                row['ref']: row['bits']
                for row in connection.execute('SELECT ref, bits FROM train_footnotes')
            }
            self.bus_stopplaces = _SqliteEntityMap(connection, 'bus_stopplaces', 'code')
            self.bus_lines = {
                row['ref']: json.loads(row['data_json'])
                for row in connection.execute('SELECT ref, data_json FROM bus_lines')
            }
            self.bus_availability = {
                row['ref']: json.loads(row['data_json'])
                for row in connection.execute('SELECT ref, data_json FROM bus_availability')
            }
            self.transfer_map = _SqliteTransferMap(connection)
            self._pattern_cache.clear()
            self._stop_pattern_cache.clear()
            self._station_hub_cache.clear()
            self._train_pair_cache.clear()
            self._build_station_bus_mappings()

    def load_snapshot(self) -> bool:
        """Load the SQLite index, building it from the legacy gzip snapshot if needed."""
        try:
            start_t = time.perf_counter()
            rebuild_database = (
                not os.path.exists(self.database_path)
                or (
                    os.path.exists(self.snapshot_path)
                    and not self._database_matches_snapshot(self.database_path, self.snapshot_path)
                )
            )
            if rebuild_database and os.path.exists(self.snapshot_path):
                database_dir = os.path.dirname(os.path.abspath(self.database_path))
                os.makedirs(database_dir, exist_ok=True)
                with tempfile.NamedTemporaryFile(
                    dir=database_dir,
                    prefix='.ovalino-timetable-',
                    suffix='.sqlite3',
                    delete=False,
                ) as temp_database:
                    temp_database_path = temp_database.name
                try:
                    self._build_database_from_file(self.snapshot_path, temp_database_path)
                    self._record_snapshot_source(temp_database_path, self.snapshot_path)
                    os.replace(temp_database_path, self.database_path)
                finally:
                    if os.path.exists(temp_database_path):
                        os.unlink(temp_database_path)
                self._load_database()
            elif os.path.exists(self.database_path):
                self._load_database()
            else:
                logger.info('Geen SQLite-index of dienstregeling snapshot gevonden')
                return False

            duration = round((time.perf_counter() - start_t) * 1000, 1)
            logger.info(
                'SQLite-dienstregeling geladen in %.1f ms (database=%d bytes, source=%d bytes): %s',
                duration,
                os.path.getsize(self.database_path),
                self.uncompressed_size_bytes,
                self.stats,
            )
            return True
        except Exception as exc:
            logger.exception('Fout bij laden van SQLite timetable-index: %s', exc)
            return False

    def save_snapshot_from_file(self, compressed_path: str) -> bool:
        """Build a bounded-memory SQLite index and atomically activate the new timetable."""
        database_temp_path = None
        snapshot_temp_path = None
        try:
            database_dir = os.path.dirname(os.path.abspath(self.database_path))
            snapshot_dir = os.path.dirname(os.path.abspath(self.snapshot_path))
            os.makedirs(database_dir, exist_ok=True)
            os.makedirs(snapshot_dir, exist_ok=True)
            with tempfile.NamedTemporaryFile(
                dir=database_dir,
                prefix='.ovalino-timetable-',
                suffix='.sqlite3',
                delete=False,
            ) as temp_database:
                database_temp_path = temp_database.name

            uncompressed_size = self._build_database_from_file(compressed_path, database_temp_path)
            with tempfile.NamedTemporaryFile(
                dir=snapshot_dir,
                prefix='.ovalino-timetable-',
                suffix='.gz',
                delete=False,
            ) as temp_snapshot:
                snapshot_temp_path = temp_snapshot.name
                with open(compressed_path, 'rb') as source:
                    shutil.copyfileobj(source, temp_snapshot)

            os.replace(snapshot_temp_path, self.snapshot_path)
            snapshot_temp_path = None
            self._record_snapshot_source(database_temp_path, self.snapshot_path)

            with self._connection_lock:
                if self._connection:
                    self._connection.close()
                    self._connection = None
                os.replace(database_temp_path, self.database_path)
                database_temp_path = None
                self._load_database()

            logger.info(
                'SQLite-dienstregeling vernieuwd (database=%d bytes, uncompressed=%d bytes): %s',
                os.path.getsize(self.database_path),
                uncompressed_size,
                self.stats,
            )
            return True
        except Exception as exc:
            logger.exception('Fout bij bouwen van SQLite timetable-index: %s', exc)
            if self._connection is None and os.path.exists(self.database_path):
                try:
                    self._load_database()
                except Exception:
                    logger.exception('De vorige SQLite-dienstregeling kon niet worden heropend')
            return False
        finally:
            for path in (database_temp_path, snapshot_temp_path):
                if path and os.path.exists(path):
                    os.unlink(path)

    def ingest_payload(self, data: Dict[str, Any]):
        """Build a temporary SQLite index from an in-memory test or small payload."""
        with self._connection_lock:
            if self._connection:
                self._connection.close()
            connection = self._connect(':memory:')
            self._build_database_from_payload(connection, data)
            self._connection = connection
            self._load_memory_metadata(connection, data)

    def _load_memory_metadata(self, connection: sqlite3.Connection, data: Dict[str, Any]):
        self.train_dataset_from = data.get('train', {}).get(
            'dataset_from',
            datetime.now(AMS_TZ).strftime('%Y-%m-%d'),
        )
        self.loaded_at = datetime.now(timezone.utc).isoformat()
        self.stats = data.get('stats', {})
        self.uncompressed_size_bytes = 0
        self.train_stations = {
            row['code']: json.loads(row['data_json'])
            for row in connection.execute('SELECT code, data_json FROM train_stations')
        }
        self.train_directions = {
            row['ref']: json.loads(row['data_json'])
            for row in connection.execute('SELECT ref, data_json FROM train_directions')
        }
        self.train_footnotes = {
            row['ref']: row['bits']
            for row in connection.execute('SELECT ref, bits FROM train_footnotes')
        }
        self.bus_stopplaces = _SqliteEntityMap(connection, 'bus_stopplaces', 'code')
        self.bus_lines = {
            row['ref']: json.loads(row['data_json'])
            for row in connection.execute('SELECT ref, data_json FROM bus_lines')
        }
        self.bus_availability = {
            row['ref']: json.loads(row['data_json'])
            for row in connection.execute('SELECT ref, data_json FROM bus_availability')
        }
        self.transfer_map = _SqliteTransferMap(connection)
        self._pattern_cache.clear()
        self._stop_pattern_cache.clear()
        self._station_hub_cache.clear()
        self._train_pair_cache.clear()
        self._build_station_bus_mappings()

    def _bus_patterns_for_stop(self, stopplace_code: str):
        if stopplace_code in self._stop_pattern_cache:
            self._stop_pattern_cache.move_to_end(stopplace_code)
            return self._stop_pattern_cache[stopplace_code]
        if not self._connection:
            return []
        with self._connection_lock:
            rows = self._connection.execute(
                'SELECT pattern_ref, time_demand_type_ref, stop_order, offset_seconds, '
                'for_boarding, for_alighting FROM bus_pattern_stops '
                'WHERE stopplace_code = ? ORDER BY pattern_ref, time_demand_type_ref, stop_order',
                (stopplace_code,),
            ).fetchall()
        patterns = [
            (
                (row['pattern_ref'], row['time_demand_type_ref']),
                row['stop_order'],
                row['offset_seconds'],
                row['for_boarding'],
                row['for_alighting'],
            )
            for row in rows
        ]
        self._stop_pattern_cache[stopplace_code] = patterns
        if len(self._stop_pattern_cache) > STOP_PATTERN_CACHE_LIMIT:
            self._stop_pattern_cache.popitem(last=False)
        return patterns

    def _get_bus_pattern(self, key: Tuple[str, str]):
        if key in self._pattern_cache:
            self._pattern_cache.move_to_end(key)
            return self._pattern_cache[key]
        if not self._connection:
            return None

        with self._connection_lock:
            row = self._connection.execute(
                'SELECT line_ref, direction_type FROM bus_patterns '
                'WHERE pattern_ref = ? AND time_demand_type_ref = ?',
                key,
            ).fetchone()
            if not row:
                return None
            stops = self._connection.execute(
                'SELECT stopplace_code, stop_order, offset_seconds, for_boarding, for_alighting '
                'FROM bus_pattern_stops WHERE pattern_ref = ? AND time_demand_type_ref = ? '
                'ORDER BY stop_order',
                key,
            ).fetchall()

        pattern = {
            'p_ref': key[0],
            't_ref': key[1],
            'line': row['line_ref'],
            'dir': row['direction_type'],
            'stops': [
                {
                    'sp': stop['stopplace_code'],
                    'ord': stop['stop_order'],
                    'sec': stop['offset_seconds'],
                    'b': stop['for_boarding'],
                    'a': stop['for_alighting'],
                }
                for stop in stops
            ],
        }
        self._pattern_cache[key] = pattern
        if len(self._pattern_cache) > PATTERN_CACHE_LIMIT:
            self._pattern_cache.popitem(last=False)
        return pattern

    def _station_hubs_for_bus_stop(self, stopplace_code: str, direction: str):
        key = (stopplace_code, direction)
        if key in self._station_hub_cache:
            self._station_hub_cache.move_to_end(key)
            return self._station_hub_cache[key]

        station_hubs = {}
        patterns = self._bus_patterns_for_stop(stopplace_code)
        if direction == 'outbound':
            for pattern_key, stop_order, _, for_boarding, _ in patterns:
                if for_boarding != 1:
                    continue
                pattern = self._get_bus_pattern(pattern_key)
                if not pattern:
                    continue
                for stop in pattern.get('stops', []):
                    if stop['ord'] <= stop_order or stop.get('a', 1) != 1:
                        continue
                    for link in self.bus_to_station.get(stop['sp'], []):
                        station_hubs.setdefault(
                            link['st'],
                            (stop['sp'], link['seconds']),
                        )
        elif direction == 'inbound':
            for pattern_key, stop_order, _, _, for_alighting in patterns:
                if for_alighting != 1:
                    continue
                pattern = self._get_bus_pattern(pattern_key)
                if not pattern:
                    continue
                for stop in pattern.get('stops', []):
                    if stop['ord'] >= stop_order or stop.get('b', 1) != 1:
                        continue
                    for link in self.bus_to_station.get(stop['sp'], []):
                        station_hubs.setdefault(
                            link['st'],
                            (stop['sp'], link['seconds']),
                        )

        self._station_hub_cache[key] = station_hubs
        if len(self._station_hub_cache) > STATION_HUB_CACHE_LIMIT:
            self._station_hub_cache.popitem(last=False)
        return station_hubs

    def _bus_journeys_for_pattern(self, key: Tuple[str, str], minimum_base_departure: int):
        if not self._connection:
            return []
        with self._connection_lock:
            rows = self._connection.execute(
                'SELECT ref, journey_number, pattern_ref, time_demand_type_ref, '
                'availability_ref, departure_seconds FROM bus_journeys '
                'WHERE pattern_ref = ? AND time_demand_type_ref = ? AND departure_seconds >= ? '
                'ORDER BY departure_seconds LIMIT 5000',
                (key[0], key[1], minimum_base_departure),
            ).fetchall()
        return [
            {
                'ref': row['ref'],
                'num': row['journey_number'],
                'p_ref': row['pattern_ref'],
                't_ref': row['time_demand_type_ref'],
                'avail': row['availability_ref'],
                'dep': row['departure_seconds'],
            }
            for row in rows
        ]

    def _train_legs_for_stations(self, from_station: str, to_station: str, min_seconds: int):
        if not self._connection:
            return []
        with self._connection_lock:
            return self._connection.execute(
                'SELECT j.ref, j.direction_ref, j.footnote_ref, j.attributes, '
                'source.stop_order AS from_order, source.departure_seconds AS departure_seconds, '
                'destination.stop_order AS to_order, destination.arrival_seconds AS arrival_seconds '
                'FROM train_stops AS source '
                'JOIN train_stops AS destination '
                'ON destination.journey_ref = source.journey_ref '
                'AND destination.stop_order > source.stop_order '
                'JOIN train_journeys AS j ON j.ref = source.journey_ref '
                'WHERE source.station_code = ? AND source.departure_seconds >= ? '
                'AND destination.station_code = ? '
                'ORDER BY source.departure_seconds LIMIT 10000',
                (from_station, min_seconds, to_station),
            ).fetchall()

    def _direct_train_station_pairs(self, from_stations, to_stations):
        from_stations = tuple(sorted({str(station).lower().strip() for station in from_stations if station}))
        to_stations = tuple(sorted({str(station).lower().strip() for station in to_stations if station}))
        if not from_stations or not to_stations or not self._connection:
            return set()

        cache_key = (from_stations, to_stations)
        if cache_key in self._train_pair_cache:
            self._train_pair_cache.move_to_end(cache_key)
            return self._train_pair_cache[cache_key]

        pairs = set()
        batch_size = 400
        with self._connection_lock:
            for from_offset in range(0, len(from_stations), batch_size):
                from_batch = from_stations[from_offset:from_offset + batch_size]
                from_placeholders = ','.join('?' for _ in from_batch)
                for to_offset in range(0, len(to_stations), batch_size):
                    to_batch = to_stations[to_offset:to_offset + batch_size]
                    to_placeholders = ','.join('?' for _ in to_batch)
                    rows = self._connection.execute(
                        'SELECT DISTINCT source.station_code AS from_station, '
                        'destination.station_code AS to_station '
                        'FROM train_stops AS source '
                        'JOIN train_stops AS destination '
                        'ON destination.journey_ref = source.journey_ref '
                        'AND destination.stop_order > source.stop_order '
                        f'WHERE source.station_code IN ({from_placeholders}) '
                        f'AND destination.station_code IN ({to_placeholders})',
                        from_batch + to_batch,
                    ).fetchall()
                    pairs.update((row['from_station'], row['to_station']) for row in rows)

        self._train_pair_cache[cache_key] = pairs
        if len(self._train_pair_cache) > TRAIN_PAIR_CACHE_LIMIT:
            self._train_pair_cache.popitem(last=False)
        return pairs

    # =========================================================================
    # DATUM & TIJD HELPERS
    # =========================================================================

    def _build_station_bus_mappings(self):
        self.station_to_bus.clear()
        self.bus_to_station.clear()

        # A. Expliciete transfers uit transfer_map overnemen
        for k, nbs in self.transfer_map.items():
            if k.startswith('bus::'):
                sp = k.replace('bus::', '')
                for nb in nbs:
                    if nb['node']['mode'] == 'train':
                        st = nb['node']['ref']
                        sec = int(nb.get('seconds', 180))
                        dist = float(nb.get('distance', 150.0))
                        self._add_station_bus_link(st, sp, sec, dist)
            elif k.startswith('train::'):
                st = k.replace('train::', '')
                for nb in nbs:
                    if nb['node']['mode'] == 'bus':
                        sp = nb['node']['ref']
                        sec = int(nb.get('seconds', 180))
                        dist = float(nb.get('distance', 150.0))
                        self._add_station_bus_link(st, sp, sec, dist)

        # A one-hundredth-degree box contains every Dutch stop within 400 meters.
        for st_code, st in self.train_stations.items():
            try:
                st_lat = float(st.get('lat', 0) or 0)
                st_lon = float(st.get('lon', 0) or 0)
            except (TypeError, ValueError):
                continue
            if not math.isfinite(st_lat) or not math.isfinite(st_lon) or st_lat == 0:
                continue

            st_name = st.get('name', '').lower().strip()
            if not self._connection:
                continue
            with self._connection_lock:
                nearby_bus_stops = self._connection.execute(
                    'SELECT code, latitude, longitude, name FROM bus_stopplaces '
                    'WHERE latitude BETWEEN ? AND ? AND longitude BETWEEN ? AND ? '
                    'ORDER BY rowid',
                    (st_lat - 0.01, st_lat + 0.01, st_lon - 0.01, st_lon + 0.01),
                ).fetchall()

            for stop in nearby_bus_stops:
                sp_code = stop['code']
                sp_lat = stop['latitude']
                sp_lon = stop['longitude']
                sp_name = stop['name'].lower().strip()
                dist = distance_meters(st_lat, st_lon, sp_lat, sp_lon)
                if dist > 400.0:
                    continue

                # Modifier checks (bijv. Noord, Zuid, Europapark)
                modifiers = ['noord', 'zuid', 'oost', 'west', 'europapark', 'centraal', 'centrum']
                st_mods = [m for m in modifiers if m in st_name]

                # Als station bijv. 'Noord' heeft (Groningen Noord), moet de bushalte ook 'Noord' bevatten
                is_substation_match = True
                if st_mods:
                    for sm in st_mods:
                        if sm not in sp_name:
                            is_substation_match = False
                            break
                else:
                    # Als het hoofdstation is ('Groningen' zonder Noord/Zuid/Europapark):
                    # Mag de bushalte GEEN sub-station modifier hebben (zoals 'Station Noord' of 'Station Europapark')
                    for sm in ['noord', 'zuid', 'oost', 'west', 'europapark']:
                        if sm in sp_name:
                            is_substation_match = False
                            break

                if not is_substation_match:
                    continue

                # Moet 'station', 'hoofdstation', 'busstation' of 'ns' in de haltenaam hebben,
                # óf pal voor het station liggen (<= 150m)
                has_station_word = any(term in sp_name for term in ['station', 'hoofdstation', 'busstation', 'ns'])
                if not has_station_word and dist > 150.0:
                    continue

                walk_sec = max(120, int(dist / 1.1))
                self._add_station_bus_link(st_code, sp_code, walk_sec, dist)

    def _add_station_bus_link(self, st_code: str, sp_code: str, walk_sec: int, dist: float):
        st_code = st_code.lower().strip()
        sp_code = sp_code.strip()
        if st_code not in self.station_to_bus:
            self.station_to_bus[st_code] = []
        if not any(item['sp'] == sp_code for item in self.station_to_bus[st_code]):
            self.station_to_bus[st_code].append({'sp': sp_code, 'seconds': walk_sec, 'distance': dist})

        if sp_code not in self.bus_to_station:
            self.bus_to_station[sp_code] = []
        if not any(item['st'] == st_code for item in self.bus_to_station[sp_code]):
            self.bus_to_station[sp_code].append({'st': st_code, 'seconds': walk_sec, 'distance': dist})

    @staticmethod
    def candidate_service_dates(after_timestamp: int) -> List[str]:
        dt = datetime.fromtimestamp(after_timestamp, tz=AMS_TZ)
        hour = dt.hour
        # Dienstregeling dag loopt van 04:00 tot 03:59 volgende dag
        if hour < 4:
            base_date = (dt - timedelta(days=1)).date()
        else:
            base_date = dt.date()

        dates = [base_date.strftime('%Y-%m-%d')]
        dates.append((base_date + timedelta(days=1)).strftime('%Y-%m-%d'))
        return dates

    @staticmethod
    def timestamp_from_service_seconds(service_date_str: str, seconds: int) -> int:
        dt = datetime.strptime(service_date_str, '%Y-%m-%d').replace(tzinfo=AMS_TZ)
        return int(dt.timestamp()) + seconds

    @staticmethod
    def seconds_from_service_midnight(service_date_str: str, timestamp: int) -> int:
        dt = datetime.strptime(service_date_str, '%Y-%m-%d').replace(tzinfo=AMS_TZ)
        return int(timestamp - dt.timestamp())

    def train_footnote_matches_date(self, footnote_ref: str, service_date: str) -> bool:
        bits = self.train_footnotes.get(footnote_ref, '')
        if not bits:
            return True
        try:
            start_dt = datetime.strptime(self.train_dataset_from, '%Y-%m-%d').date()
            cur_dt = datetime.strptime(service_date, '%Y-%m-%d').date()
            idx = (cur_dt - start_dt).days
            return 0 <= idx < len(bits) and bits[idx] == '1'
        except Exception:
            return True

    def bus_availability_matches_date(self, avail_ref: str, service_date: str) -> bool:
        avail = self.bus_availability.get(avail_ref)
        if not avail:
            return True
        fdate = avail.get('from', '')
        tdate = avail.get('to', '')
        if fdate and service_date < fdate:
            return False
        if tdate and service_date > tdate:
            return False
        bits = avail.get('bits', '')
        if not bits:
            return True
        try:
            start_dt = datetime.strptime(fdate, '%Y-%m-%d').date()
            cur_dt = datetime.strptime(service_date, '%Y-%m-%d').date()
            idx = (cur_dt - start_dt).days
            return 0 <= idx < len(bits) and bits[idx] == '1'
        except Exception:
            return True

    # =========================================================================
    # TERMINAL NODES & WALKING
    # =========================================================================

    def terminal_nodes(self, mode: str, ref: str) -> List[Dict[str, Any]]:
        """Zoek start- of eindknooppunt inclusief alle overstap- en loopburen uit transfer_map."""
        terminals = [{
            'node': {'mode': mode, 'ref': ref, 'label': self.node_label(mode, ref)},
            'seconds': 0,
            'distance': 0.0
        }]

        key = f"{mode}::{ref}"
        seen_refs = {ref}
        if key in self.transfer_map:
            for nb in self.transfer_map[key]:
                n_ref = nb['node']['ref']
                if n_ref not in seen_refs:
                    seen_refs.add(n_ref)
                    terminals.append({
                        'node': nb['node'],
                        'seconds': int(nb.get('seconds', 180)),
                        'distance': float(nb.get('distance', 150.0))
                    })

        # Voeg ook automatisch gekoppelde knooppunten toe
        if mode == 'train' and ref in self.station_to_bus:
            for link in self.station_to_bus[ref]:
                sp = link['sp']
                if sp not in seen_refs:
                    seen_refs.add(sp)
                    terminals.append({
                        'node': {'mode': 'bus', 'ref': sp, 'label': self.node_label('bus', sp)},
                        'seconds': link['seconds'],
                        'distance': link['distance']
                    })
        elif mode == 'bus' and ref in self.bus_to_station:
            for link in self.bus_to_station[ref]:
                st = link['st']
                if st not in seen_refs:
                    seen_refs.add(st)
                    terminals.append({
                        'node': {'mode': 'train', 'ref': st, 'label': self.node_label('train', st)},
                        'seconds': link['seconds'],
                        'distance': link['distance']
                    })

        return terminals

    def node_label(self, mode: str, ref: str) -> str:
        if mode == 'train':
            st = self.train_stations.get(ref)
            return st['name'] if st else ref.upper()
        else:
            sp = self.bus_stopplaces.get(ref)
            if sp:
                name = sp['name']
                town = sp.get('town', '')
                return f"{name}, {town}" if town and town.lower() not in name.lower() else name
            return ref

    def node_coords(self, mode: str, ref: str) -> Optional[Tuple[float, float]]:
        if mode == 'train':
            st = self.train_stations.get(ref)
            if st and st.get('lat') and st.get('lon'):
                return float(st['lat']), float(st['lon'])
        else:
            sp = self.bus_stopplaces.get(ref)
            if sp and sp.get('lat') and sp.get('lon'):
                return float(sp['lat']), float(sp['lon'])
        return None

    # =========================================================================
    # DIRECTE LEGS (BUS & TREIN)
    # =========================================================================

    def pattern_destination_label(self, pattern: Dict[str, Any], line: Dict[str, Any]) -> str:
        """Bepaalt de daadwerkelijke eindbestemming van de rit (zoals getoond op de buslijn)."""
        stops = pattern.get('stops', [])
        if stops:
            last_sp_code = stops[-1].get('sp', '')
            sp = self.bus_stopplaces.get(last_sp_code)
            if sp:
                name = sp.get('name', '').strip()
                town = sp.get('town', '').strip()
                n_low = name.lower()
                t_low = town.lower()
                
                if n_low in ['station', 'busstation', 'ns']:
                    dest = f"{town} Station" if town else name
                elif n_low in ['hoofdstation', 'centraal station']:
                    dest = f"{town} Hoofdstation" if town and t_low not in n_low else name
                elif town and t_low not in n_low:
                    dest = f"{town}, {name}"
                else:
                    dest = name

                if dest:
                    return f"richting {dest}"

        raw_name = line.get('name', '')
        if raw_name:
            if ' - ' in raw_name:
                parts = [p.strip() for p in raw_name.split(' - ')]
                dir_type = str(pattern.get('dir', '1')).strip()
                if dir_type == '2' and len(parts) >= 2:
                    return f"richting {parts[0]}"
                elif len(parts) >= 2:
                    return f"richting {parts[-1]}"
            if not raw_name.lower().startswith('richting'):
                return f"richting {raw_name}"
            return raw_name
        return ''

    @staticmethod
    def _realtime_status(delay_store: Any, journey_ref: str, from_ref: str, to_ref: str) -> Tuple[int, bool]:
        if not delay_store:
            return 0, False
        records = (
            delay_store.get_record(journey_ref, from_ref),
            delay_store.get_record(journey_ref, to_ref),
        )
        available_records = [record for record in records if record]
        delay_seconds = max(
            (record.delay_seconds for record in available_records),
            default=0,
        )
        is_cancelled = any(record.is_cancelled for record in available_records)
        return delay_seconds, is_cancelled

    def find_direct_bus_legs(self, from_sp: str, to_sp: str, after_timestamp: int, limit: int = 15, delay_store: Any = None) -> List[Dict[str, Any]]:
        """Zoekt directe bus/veerboot ritten tussen twee stopplaces."""
        if from_sp == to_sp:
            return []

        from_patterns = self._bus_patterns_for_stop(from_sp)
        to_patterns = self._bus_patterns_for_stop(to_sp)

        if not from_patterns or not to_patterns:
            return []

        # Maak snelle lookup van aankomst stopplace per patroon
        to_map: Dict[Tuple[str, str], Tuple[int, int, int]] = {}
        for pk, ord_val, sec_val, _, a_val in to_patterns:
            if a_val == 1:
                to_map[pk] = (ord_val, sec_val, a_val)

        matching_patterns = []
        for pk, from_ord, from_sec, b_val, _ in from_patterns:
            if b_val != 1 or pk not in to_map:
                continue
            to_ord, to_sec, to_a = to_map[pk]
            if to_ord > from_ord:
                pattern = self._get_bus_pattern(pk)
                if pattern:
                    matching_patterns.append((pattern, from_ord, from_sec, to_ord, to_sec))

        if not matching_patterns:
            return []

        service_dates = self.candidate_service_dates(after_timestamp)
        from_label = self.node_label('bus', from_sp)
        to_label = self.node_label('bus', to_sp)

        legs = []
        for service_date in service_dates:
            min_seconds = max(
                0,
                self.seconds_from_service_midnight(service_date, after_timestamp)
                - REALTIME_DEPARTURE_LOOKBACK_SECONDS,
            )

            for pattern, from_ord, from_sec, to_ord, to_sec in matching_patterns:
                pk = (pattern['p_ref'], pattern['t_ref'])
                journeys = self._bus_journeys_for_pattern(pk, min_seconds - from_sec)

                line = self.bus_lines.get(pattern.get('line', ''), {})
                line_code = line.get('code', 'Bus')
                line_name = line.get('name', '')
                line_color = line.get('color', '#861121')
                text_color = line.get('text_color', '#FFFFFF')
                service_mode = line.get('mode', 'bus')

                for j in journeys:
                    dep_base = j.get('dep', 0)
                    if dep_base + from_sec < min_seconds:
                        continue

                    avail_ref = j.get('avail', '')
                    if not self.bus_availability_matches_date(avail_ref, service_date):
                        continue

                    dep_ts = self.timestamp_from_service_seconds(service_date, dep_base + from_sec)
                    arr_ts = self.timestamp_from_service_seconds(service_date, dep_base + to_sec)

                    if arr_ts <= dep_ts:
                        continue

                    j_ref = j.get('ref', '')
                    delay_sec, is_canc = self._realtime_status(
                        delay_store,
                        j_ref,
                        from_sp,
                        to_sp,
                    )
                    if is_canc:
                        continue

                    eff_dep = dep_ts + delay_sec
                    eff_arr = arr_ts + delay_sec
                    if eff_dep < after_timestamp:
                        continue

                    legs.append({
                        'mode': 'bus',
                        'service_mode': service_mode,
                        'journey_ref': j_ref,
                        'service_date': service_date,
                        'base_departure_seconds': dep_base,
                        'service_journey_pattern_ref': pattern['p_ref'],
                        'time_demand_type_ref': pattern['t_ref'],
                        'from_order': from_ord,
                        'to_order': to_ord,
                        'line': line_code,
                        'line_name': self.pattern_destination_label(pattern, line),
                        'colour': line_color or '#861121',
                        'text_colour': text_color or '#FFFFFF',
                        'from_node': {'mode': 'bus', 'ref': from_sp, 'label': from_label},
                        'to_node': {'mode': 'bus', 'ref': to_sp, 'label': to_label},
                        'departure_timestamp': dep_ts,
                        'arrival_timestamp': arr_ts,
                        'effective_departure_timestamp': eff_dep,
                        'effective_arrival_timestamp': eff_arr,
                        'delay_seconds': delay_sec,
                        'is_cancelled': is_canc,
                        'realtime_delay_seconds': delay_sec,
                        'realtime_is_cancelled': is_canc,
                    })

        legs.sort(key=lambda l: l['effective_departure_timestamp'])
        # Dedupliceren op departure timestamp en line
        unique_legs = []
        seen = set()
        for leg in legs:
            key = (leg['effective_departure_timestamp'], leg['line'], leg['journey_ref'])
            if key not in seen:
                seen.add(key)
                unique_legs.append(leg)
                if len(unique_legs) >= limit:
                    break

        return unique_legs

    def find_direct_train_legs(self, from_st: str, to_st: str, after_timestamp: int, limit: int = 15, delay_store: Any = None) -> List[Dict[str, Any]]:
        """Zoekt directe treinritten tussen twee stations."""
        from_st = from_st.lower().strip()
        to_st = to_st.lower().strip()
        if from_st == to_st:
            return []

        service_dates = self.candidate_service_dates(after_timestamp)
        from_label = self.node_label('train', from_st)
        to_label = self.node_label('train', to_st)

        legs = []
        for service_date in service_dates:
            min_seconds = max(
                0,
                self.seconds_from_service_midnight(service_date, after_timestamp)
                - REALTIME_DEPARTURE_LOOKBACK_SECONDS,
            )
            train_rows = self._train_legs_for_stations(from_st, to_st, min_seconds)
            for row in train_rows:
                fn_ref = row['footnote_ref']
                if not self.train_footnote_matches_date(fn_ref, service_date):
                    continue

                dep_sec = row['departure_seconds']
                arr_sec = row['arrival_seconds']
                if dep_sec < min_seconds:
                    continue

                dep_ts = self.timestamp_from_service_seconds(service_date, dep_sec)
                arr_ts = self.timestamp_from_service_seconds(service_date, arr_sec)

                if arr_ts <= dep_ts:
                    continue

                dir_info = self.train_directions.get(row['direction_ref'], {})
                train_type = dir_info.get('type') or 'Sprinter'
                train_dest = dir_info.get('dest', '')

                # NS/Arriva treincodes
                t_lower = train_type.lower()
                if 'intercity' in t_lower or 'sneltrein' in t_lower or 'express' in t_lower:
                    badge = 'IC'
                elif 'sprinter' in t_lower or 'stoptrein' in t_lower:
                    badge = 'SPR'
                else:
                    badge = train_type[:4].upper()

                j_ref = row['ref']
                delay_sec, is_canc = self._realtime_status(
                    delay_store,
                    j_ref,
                    from_st,
                    to_st,
                )
                if is_canc:
                    continue

                eff_dep = dep_ts + delay_sec
                eff_arr = arr_ts + delay_sec
                if eff_dep < after_timestamp:
                    continue

                legs.append({
                    'mode': 'train',
                    'service_mode': 'train',
                    'journey_ref': j_ref,
                    'service_date': service_date,
                    'from_order': row['from_order'],
                    'to_order': row['to_order'],
                    'line': badge,
                    'line_name': f"{train_type} richting {train_dest}" if train_dest else train_type,
                    'colour': '#003082',
                    'text_colour': '#FFFFFF',
                    'from_node': {'mode': 'train', 'ref': from_st, 'label': from_label},
                    'to_node': {'mode': 'train', 'ref': to_st, 'label': to_label},
                    'departure_timestamp': dep_ts,
                    'arrival_timestamp': arr_ts,
                    'effective_departure_timestamp': eff_dep,
                    'effective_arrival_timestamp': eff_arr,
                    'delay_seconds': delay_sec,
                    'is_cancelled': is_canc,
                    'realtime_delay_seconds': delay_sec,
                    'realtime_is_cancelled': is_canc,
                    'attributes': row['attributes'],
                })

        legs.sort(key=lambda l: l['effective_departure_timestamp'])
        unique_legs = []
        seen = set()
        for leg in legs:
            key = (leg['effective_departure_timestamp'], leg['journey_ref'])
            if key not in seen:
                seen.add(key)
                unique_legs.append(leg)
                if len(unique_legs) >= limit:
                    break

        return unique_legs

    # =========================================================================
    # MULTI-MODALE REISPLANNER (RAPTOR / CONNECTION SEARCH)
    # =========================================================================

    def plan_journey(
        self,
        from_mode: str,
        from_ref: str,
        to_mode: str,
        to_ref: str,
        after_timestamp: int,
        limit: int = 5,
        min_transfer_seconds: int = 240,
        max_transfers: int = 3,
        delay_store: Any = None
    ) -> List[Dict[str, Any]]:
        """Berekent een complete reis met overstappen tussen bus, trein en boot."""
        start_t = time.perf_counter()
        from_terminals = self.terminal_nodes(from_mode, from_ref)
        to_terminals = self.terminal_nodes(to_mode, to_ref)

        candidates: List[Dict[str, Any]] = []

        # 1. Directe verbindingen (0 overstappen)
        for orig in from_terminals:
            orig_node = orig['node']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                dest_node = dest['node']
                dest_walk = dest['seconds']

                if orig_node['mode'] == 'bus' and dest_node['mode'] == 'bus':
                    legs = self.find_direct_bus_legs(
                        orig_node['ref'], dest_node['ref'],
                        after_timestamp + orig_walk, limit * 2, delay_store
                    )
                    for leg in legs:
                        candidates.append({'legs': [leg]})
                elif orig_node['mode'] == 'train' and dest_node['mode'] == 'train':
                    legs = self.find_direct_train_legs(
                        orig_node['ref'], dest_node['ref'],
                        after_timestamp + orig_walk, limit * 2, delay_store
                    )
                    for leg in legs:
                        candidates.append({'legs': [leg]})

        # Directe afstanden berekenen voor detour verificatie
        orig_coords = self.node_coords(from_mode, from_ref)
        dest_coords = self.node_coords(to_mode, to_ref)
        direct_dist = distance_meters(orig_coords[0], orig_coords[1], dest_coords[0], dest_coords[1]) if orig_coords and dest_coords else 20000.0

        # 2. 1-Overstap verbindingen
        if max_transfers >= 1:
            # A. Bus -> Bus overstappen
            candidates.extend(self._find_bus_bus_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, direct_dist, orig_coords, dest_coords, delay_store))

            # B. Bus -> Trein overstappen
            candidates.extend(self._find_bus_train_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))

            # C. Trein -> Bus overstappen
            candidates.extend(self._find_train_bus_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))

            # D. Trein -> Trein overstappen
            candidates.extend(self._find_train_train_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))

        # 3. 2-Overstap verbindingen (Bus -> Trein -> Bus / Bus -> Bus -> Bus)
        if max_transfers >= 2 and len(candidates) < limit * 3:
            candidates.extend(self._find_bus_train_bus_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))
            candidates.extend(self._find_train_train_bus_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))
            candidates.extend(self._find_bus_train_train_transfers(from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store))

        # 4. Validatie en Logische Filtering (Anti-backtracking & Detour)
        valid_itineraries = []
        for it in candidates:
            if self._validate_itinerary(it, from_ref, to_ref, direct_dist):
                valid_itineraries.append(it)

        # 5. Pareto Dominance en Chronologische Sortering
        final_itineraries = self._filter_and_sort_itineraries(valid_itineraries, limit)

        duration_ms = round((time.perf_counter() - start_t) * 1000, 2)
        logger.debug("Plan %s::%s -> %s::%s in %.2f ms (%d opties)", from_mode, from_ref, to_mode, to_ref, duration_ms, len(final_itineraries))
        return final_itineraries

    # =========================================================================
    # OVERSTAP SUB-ROUTINES
    # =========================================================================

    def _find_bus_bus_transfers(
        self,
        from_terminals: List[Dict[str, Any]],
        to_terminals: List[Dict[str, Any]],
        after_timestamp: int,
        min_transfer_seconds: int,
        limit: int,
        direct_dist: float,
        orig_coords: Optional[Tuple[float, float]],
        dest_coords: Optional[Tuple[float, float]],
        delay_store: Any
    ) -> List[Dict[str, Any]]:
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'bus':
                continue
            orig_sp = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'bus':
                    continue
                dest_sp = dest['node']['ref']

                # Vind gemeenschappelijke overstap-stopplaces
                from_pats = self._bus_patterns_for_stop(orig_sp)
                to_pats = self._bus_patterns_for_stop(dest_sp)

                # Welke stopplaces zijn bereikbaar vanaf orig_sp?
                reach_from: Set[str] = set()
                for pk, o_ord, _, b, _ in from_pats:
                    if b == 1:
                        p = self._get_bus_pattern(pk)
                        if p:
                            for s in p.get('stops', []):
                                if s['ord'] > o_ord and s.get('a', 1) == 1:
                                    reach_from.add(s['sp'])

                # Welke stopplaces kunnen naar dest_sp rijden?
                reach_to: Set[str] = set()
                for pk, d_ord, _, _, a in to_pats:
                    if a == 1:
                        p = self._get_bus_pattern(pk)
                        if p:
                            for s in p.get('stops', []):
                                if s['ord'] < d_ord and s.get('b', 1) == 1:
                                    reach_to.add(s['sp'])

                common_hubs = list(reach_from.intersection(reach_to))
                if not common_hubs:
                    continue

                # Sorteer hubs op geometrische detour (Hoofdstation eerst, geen gekke omwegen)
                scored_hubs = []
                for hub_sp in common_hubs:
                    score = self._hub_detour_score(hub_sp, orig_coords, dest_coords, direct_dist)
                    scored_hubs.append((score, hub_sp))
                scored_hubs.sort(key=lambda x: x[0])

                # Maximaal de beste 4 hubs onderzoeken
                for _, hub_sp in scored_hubs[:4]:
                    leg1_opts = self.find_direct_bus_legs(orig_sp, hub_sp, after_timestamp + orig_walk, 3, delay_store)
                    for leg1 in leg1_opts:
                        arr_time = leg1['effective_arrival_timestamp']
                        min_dep = arr_time + min_transfer_seconds
                        leg2_opts = self.find_direct_bus_legs(hub_sp, dest_sp, min_dep, 2, delay_store)
                        seen_connecting_lines = set()
                        for leg2 in leg2_opts:
                            if leg1['line'] == leg2['line'] and leg1.get('direction_type') != leg2.get('direction_type'):
                                continue
                            
                            wait_seconds = leg2['effective_departure_timestamp'] - arr_time
                            # Geen absurde overstaptijden van meer dan 35 minuten
                            if wait_seconds > 2100:
                                continue

                            # Neem alleen de eerste aansluiting per lijn
                            if leg2['line'] in seen_connecting_lines:
                                continue
                            seen_connecting_lines.add(leg2['line'])

                            results.append({'legs': [leg1, leg2]})
        return results

    def _find_bus_train_transfers(
        self,
        from_terminals: List[Dict[str, Any]],
        to_terminals: List[Dict[str, Any]],
        after_timestamp: int,
        min_transfer_seconds: int,
        limit: int,
        delay_store: Any
    ) -> List[Dict[str, Any]]:
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'bus':
                continue
            orig_sp = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'train':
                    continue
                dest_st = dest['node']['ref']

                # Welke treinstations kunnen via een bus bereikt worden vanaf orig_sp?
                station_hubs = self._station_hubs_for_bus_stop(orig_sp, 'outbound')
                reachable_pairs = self._direct_train_station_pairs(
                    station_hubs.keys(),
                    (dest_st,),
                )
                station_hubs = {
                    station: hub
                    for station, hub in station_hubs.items()
                    if (station, dest_st) in reachable_pairs
                }

                # Voor elk bereikbaar station: bereken bus + trein
                for st_code, (matching_bus_sp, walk_sec) in station_hubs.items():
                    if st_code == dest_st:
                        continue
                    leg1_opts = self.find_direct_bus_legs(orig_sp, matching_bus_sp, after_timestamp + orig_walk, limit * 2, delay_store)
                    for leg1 in leg1_opts:
                        arr_time = leg1['effective_arrival_timestamp']
                        min_dep = arr_time + walk_sec + min_transfer_seconds
                        leg2_opts = self.find_direct_train_legs(st_code, dest_st, min_dep, 2, delay_store)
                        seen_trains = set()
                        for leg2 in leg2_opts:
                            wait_sec = leg2['effective_departure_timestamp'] - arr_time - walk_sec
                            if wait_sec > 2400: # Max 40 min wachttijd
                                continue
                            if leg2['line'] in seen_trains:
                                continue
                            seen_trains.add(leg2['line'])
                            results.append({'legs': [leg1, leg2]})
        return results

    def _find_train_bus_transfers(
        self,
        from_terminals: List[Dict[str, Any]],
        to_terminals: List[Dict[str, Any]],
        after_timestamp: int,
        min_transfer_seconds: int,
        limit: int,
        delay_store: Any
    ) -> List[Dict[str, Any]]:
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'train':
                continue
            orig_st = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'bus':
                    continue
                dest_sp = dest['node']['ref']

                # Welke bushaltes kunnen naar dest_sp rijden én liggen bij een treinstation?
                station_hubs = self._station_hubs_for_bus_stop(dest_sp, 'inbound')
                reachable_pairs = self._direct_train_station_pairs(
                    (orig_st,),
                    station_hubs.keys(),
                )
                station_hubs = {
                    station: hub
                    for station, hub in station_hubs.items()
                    if (orig_st, station) in reachable_pairs
                }

                # Voor elk bereikbaar station: bereken trein + bus
                for st_code, (matching_bus_sp, walk_sec) in station_hubs.items():
                    if st_code == orig_st:
                        continue
                    leg1_opts = self.find_direct_train_legs(orig_st, st_code, after_timestamp + orig_walk, limit * 2, delay_store)
                    for leg1 in leg1_opts:
                        arr_time = leg1['effective_arrival_timestamp']
                        min_dep = arr_time + walk_sec + min_transfer_seconds
                        leg2_opts = self.find_direct_bus_legs(matching_bus_sp, dest_sp, min_dep, 2, delay_store)
                        seen_buses = set()
                        for leg2 in leg2_opts:
                            wait_sec = leg2['effective_departure_timestamp'] - arr_time - walk_sec
                            if wait_sec > 2100:
                                continue
                            if leg2['line'] in seen_buses:
                                continue
                            seen_buses.add(leg2['line'])
                            results.append({'legs': [leg1, leg2]})
        return results

    def _find_train_train_transfers(
        self,
        from_terminals: List[Dict[str, Any]],
        to_terminals: List[Dict[str, Any]],
        after_timestamp: int,
        min_transfer_seconds: int,
        limit: int,
        delay_store: Any
    ) -> List[Dict[str, Any]]:
        results = []
        # Belangrijkste treinknooppunten in het noorden en oosten
        hubs = ['gn', 'ass', 'zw', 'mep', 'ls', 'wsm', 'bdc', 'shl', 'ut']

        for orig in from_terminals:
            if orig['node']['mode'] != 'train':
                continue
            orig_st = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'train':
                    continue
                dest_st = dest['node']['ref']
                reachable_from_origin = self._direct_train_station_pairs((orig_st,), hubs)
                reachable_to_destination = self._direct_train_station_pairs(hubs, (dest_st,))

                for hub in hubs:
                    if (
                        hub == orig_st
                        or hub == dest_st
                        or (orig_st, hub) not in reachable_from_origin
                        or (hub, dest_st) not in reachable_to_destination
                    ):
                        continue

                    leg1_opts = self.find_direct_train_legs(orig_st, hub, after_timestamp + orig_walk, limit * 2, delay_store)
                    for leg1 in leg1_opts:
                        arr_time = leg1['effective_arrival_timestamp']
                        min_dep = arr_time + min_transfer_seconds
                        leg2_opts = self.find_direct_train_legs(hub, dest_st, min_dep, 2, delay_store)
                        seen_trains = set()
                        for leg2 in leg2_opts:
                            wait_sec = leg2['effective_departure_timestamp'] - arr_time
                            if wait_sec > 2700: # Max 45 min wachttijd
                                continue
                            if leg2['line'] in seen_trains:
                                continue
                            seen_trains.add(leg2['line'])
                            results.append({'legs': [leg1, leg2]})
        return results

    def _find_bus_train_bus_transfers(
        self,
        from_terminals: List[Dict[str, Any]],
        to_terminals: List[Dict[str, Any]],
        after_timestamp: int,
        min_transfer_seconds: int,
        limit: int,
        delay_store: Any
    ) -> List[Dict[str, Any]]:
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'bus':
                continue
            orig_sp = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'bus':
                    continue
                dest_sp = dest['node']['ref']

                # Vind stations bereikbaar per bus vanaf orig_sp
                st1_hubs = self._station_hubs_for_bus_stop(orig_sp, 'outbound')

                # Vind stations met een busverbinding naar dest_sp
                st2_hubs = self._station_hubs_for_bus_stop(dest_sp, 'inbound')
                train_pairs = self._direct_train_station_pairs(
                    st1_hubs.keys(),
                    st2_hubs.keys(),
                )

                for st1_code, (st1_bus, w1) in st1_hubs.items():
                    onward_hubs = [
                        (st2_code, hub)
                        for st2_code, hub in st2_hubs.items()
                        if st2_code != st1_code and (st1_code, st2_code) in train_pairs
                    ]
                    if not onward_hubs:
                        continue

                    leg1_opts = self.find_direct_bus_legs(orig_sp, st1_bus, after_timestamp + orig_walk, 2, delay_store)
                    for leg1 in leg1_opts:
                        arr1 = leg1['effective_arrival_timestamp']
                        min_dep_t = arr1 + w1 + min_transfer_seconds

                        for st2_code, (st2_bus, w2) in onward_hubs:
                            leg2_opts = self.find_direct_train_legs(st1_code, st2_code, min_dep_t, 1, delay_store)
                            for leg2 in leg2_opts:
                                arr2 = leg2['effective_arrival_timestamp']
                                min_dep_b = arr2 + w2 + min_transfer_seconds
                                leg3_opts = self.find_direct_bus_legs(st2_bus, dest_sp, min_dep_b, 1, delay_store)
                                for leg3 in leg3_opts:
                                    results.append({'legs': [leg1, leg2, leg3]})
                                    if len(results) >= limit:
                                        return results
        return results

    def _find_train_train_bus_transfers(self, from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store):
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'train':
                continue
            orig_st = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'bus':
                    continue
                dest_sp = dest['node']['ref']
                first_leg_pairs = self._direct_train_station_pairs(
                    (orig_st,),
                    ('zw', 'mep', 'ass', 'gn'),
                )
                possible_second_legs = {}
                for hub_st in ('zw', 'mep', 'ass', 'gn'):
                    if hub_st == orig_st:
                        continue
                    second_leg_pairs = self._direct_train_station_pairs(
                        (hub_st,),
                        ('gn', 'ass', 'hr', 'bdc'),
                    )
                    possible_second_legs[hub_st] = [
                        st2
                        for st2 in ('gn', 'ass', 'hr', 'bdc')
                        if st2 != hub_st and (hub_st, st2) in second_leg_pairs
                        and self._station_bus_sp(st2)
                    ]

                for hub_st in ['zw', 'mep', 'ass', 'gn']:
                    st2_candidates = possible_second_legs.get(hub_st, [])
                    if (orig_st, hub_st) not in first_leg_pairs or not st2_candidates:
                        continue
                    leg1_opts = self.find_direct_train_legs(orig_st, hub_st, after_timestamp + orig_walk, 2, delay_store)
                    for leg1 in leg1_opts:
                        min_dep = leg1['effective_arrival_timestamp'] + min_transfer_seconds
                        for st2 in st2_candidates:
                            st2_bus = self._station_bus_sp(st2)
                            if not st2_bus:
                                continue
                            leg2_opts = self.find_direct_train_legs(hub_st, st2, min_dep, 1, delay_store)
                            for leg2 in leg2_opts:
                                min_dep2 = leg2['effective_arrival_timestamp'] + 180 + min_transfer_seconds
                                leg3_opts = self.find_direct_bus_legs(st2_bus, dest_sp, min_dep2, 1, delay_store)
                                for leg3 in leg3_opts:
                                    results.append({'legs': [leg1, leg2, leg3]})
                                    if len(results) >= limit:
                                        return results
        return results

    def _find_bus_train_train_transfers(self, from_terminals, to_terminals, after_timestamp, min_transfer_seconds, limit, delay_store):
        results = []
        for orig in from_terminals:
            if orig['node']['mode'] != 'bus':
                continue
            orig_sp = orig['node']['ref']
            orig_walk = orig['seconds']

            for dest in to_terminals:
                if dest['node']['mode'] != 'train':
                    continue
                dest_st = dest['node']['ref']
                first_hubs = ('gn', 'ass', 'hr', 'bdc')
                second_hubs = ('zw', 'mep', 'ass')
                reachable_to_destination = self._direct_train_station_pairs(
                    second_hubs,
                    (dest_st,),
                )
                reachable_first_legs = self._direct_train_station_pairs(
                    first_hubs,
                    second_hubs,
                )

                for st1 in first_hubs:
                    possible_second_hubs = [
                        hub_st
                        for hub_st in second_hubs
                        if hub_st != st1
                        and hub_st != dest_st
                        and (st1, hub_st) in reachable_first_legs
                        and (hub_st, dest_st) in reachable_to_destination
                    ]
                    if not possible_second_hubs:
                        continue
                    st1_bus = self._station_bus_sp(st1)
                    if not st1_bus:
                        continue
                    leg1_opts = self.find_direct_bus_legs(orig_sp, st1_bus, after_timestamp + orig_walk, 2, delay_store)
                    for leg1 in leg1_opts:
                        min_dep = leg1['effective_arrival_timestamp'] + 180 + min_transfer_seconds
                        for hub_st in possible_second_hubs:
                            leg2_opts = self.find_direct_train_legs(st1, hub_st, min_dep, 1, delay_store)
                            for leg2 in leg2_opts:
                                min_dep2 = leg2['effective_arrival_timestamp'] + min_transfer_seconds
                                leg3_opts = self.find_direct_train_legs(hub_st, dest_st, min_dep2, 1, delay_store)
                                for leg3 in leg3_opts:
                                    results.append({'legs': [leg1, leg2, leg3]})
                                    if len(results) >= limit:
                                        return results
        return results

    def _station_bus_sp(self, st_code: str) -> Optional[str]:
        st_code = st_code.lower().strip()
        if st_code in self.station_to_bus and self.station_to_bus[st_code]:
            return self.station_to_bus[st_code][0]['sp']
        return None

    def _hub_detour_score(self, hub_sp: str, orig_coords: Optional[Tuple[float, float]], dest_coords: Optional[Tuple[float, float]], direct_dist: float) -> float:
        if not orig_coords or not dest_coords or direct_dist <= 0:
            return 1000.0
        hub_c = self.node_coords('bus', hub_sp)
        if not hub_c:
            return 1000.0

        d1 = distance_meters(orig_coords[0], orig_coords[1], hub_c[0], hub_c[1])
        d2 = distance_meters(hub_c[0], hub_c[1], dest_coords[0], dest_coords[1])
        return (d1 + d2) / max(100.0, direct_dist)

    def _validate_itinerary(self, itinerary: Dict[str, Any], orig_ref: str, dest_ref: str, direct_dist: float) -> bool:
        legs = itinerary.get('legs', [])
        if not legs:
            return False

        # Geen cyclus / dubbele haltes
        visited = set()
        for i, leg in enumerate(legs):
            f_ref = leg['from_node']['ref']
            t_ref = leg['to_node']['ref']

            if f_ref in visited or t_ref in visited:
                return False
            visited.add(f_ref)

            # Eerste legs mogen niet al de eindhalte bezoeken
            if i < len(legs) - 1 and (f_ref == dest_ref or t_ref == dest_ref):
                return False

            # Tijd moet chronologisch oplopen
            if leg['arrival_timestamp'] <= leg['departure_timestamp']:
                return False
            if i > 0:
                prev_arr = legs[i - 1]['arrival_timestamp']
                if leg['departure_timestamp'] < prev_arr:
                    return False

        # Detour check: totale hemelsbrede afstand van legs mag niet > 2.6x zijn bij langere reizen
        if direct_dist > 5000:
            total_leg_dist = 0.0
            for leg in legs:
                c1 = self.node_coords(leg['from_node']['mode'], leg['from_node']['ref'])
                c2 = self.node_coords(leg['to_node']['mode'], leg['to_node']['ref'])
                if c1 and c2:
                    total_leg_dist += distance_meters(c1[0], c1[1], c2[0], c2[1])
            if total_leg_dist > direct_dist * 2.6:
                return False

        return True

    def _filter_and_sort_itineraries(self, itineraries: List[Dict[str, Any]], limit: int) -> List[Dict[str, Any]]:
        if not itineraries:
            return []

        # Sorteer primair op vertrektijd, secundair op aankomsttijd
        itineraries.sort(key=lambda it: (
            it['legs'][0]['effective_departure_timestamp'],
            it['legs'][-1]['effective_arrival_timestamp']
        ))

        filtered = []
        for it in itineraries:
            dep_ts = it['legs'][0]['effective_departure_timestamp']
            arr_ts = it['legs'][-1]['effective_arrival_timestamp']
            lines = tuple(l['line'] for l in it['legs'])

            # Pareto check: bij zelfde vertrektijd bewaar ALLEEN de snelste aankomst
            is_dominated = False
            for existing in filtered:
                ex_dep = existing['legs'][0]['effective_departure_timestamp']
                ex_arr = existing['legs'][-1]['effective_arrival_timestamp']
                if ex_dep == dep_ts and ex_arr < arr_ts:
                    is_dominated = True
                    break
                if ex_dep == dep_ts and ex_arr == arr_ts:
                    ex_lines = tuple(l['line'] for l in existing['legs'])
                    if ex_lines == lines:
                        is_dominated = True
                        break

            if is_dominated:
                continue

            filtered.append(it)
            if len(filtered) >= limit:
                break

        return filtered
