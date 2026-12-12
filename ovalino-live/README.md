# Ovalino Live

Twee Python-services voor actuele NDOV-realtimegegevens en reisplanning.

## Doel

Ovalino Live is een aparte module die:

- continu verbinding maakt met NDOV ZeroMQ-datastromen
- specifieke envelopes voor KV78Turbo (bussen) en InfoPlus (treinen) abonnementeert
- ritmutaties, vertragingen en vervallen ritten ontleedt
- actuele data beschikbaar maakt via een REST API
- WordPress/Ovalino de meest recente data laat opvragen zonder dat de shared hosting zelf ZeroMQ hoeft te draaien

> Let op: voor actuele busvertrektijden gebruiken we de KV78Turbo feed op `7817`. Dit is de juiste stream voor de Qbuzz/EBS-gegevens; de oude BISON/KV17-feed op `7658` is hier niet de juiste bron.
> De service ondersteunt hiervoor nu CTX-berichten met `\G`, `\T` en `\L` en kan ook tijden verwerken zoals `24:14:03` die na middernacht voorkomen.

## Architectuur

1. De realtime-service draait als `ovalino-live` op een VPS.
2. De planner draait als apart proces (`ovalino-planner`) op dezelfde VPS; diens API luistert alleen op `127.0.0.1:8001`.
3. De realtime-service maakt twee ZeroMQ-verbindingen:
   - `tcp://pubsub.besteffort.ndovloket.nl:7817` voor KV78Turbo
   - `tcp://pubsub.besteffort.ndovloket.nl:7664` voor InfoPlus
4. Realtimevertragingen worden atomisch naar een lokaal snapshotbestand geschreven; de planner ververst zijn kleine realtime-index periodiek.
5. De realtime-service blijft het publieke API-adres aanbieden en proxy't plannerverzoeken intern naar de planner. WordPress vraagt data op via REST:
   - `GET /api/delays`
   - `GET /api/health`
   - `GET /api/plan`
   - `POST /api/sync/timetable`
6. WordPress kan de vertragingen uit `/api/delays` gebruiken om `wp_ovhi_realtime_delays` te vullen; de Python-planner gebruikt dezelfde vertragingen bij het berekenen van routes.

## Installatie

1. Maak een VPS met Python 3.11+.
2. Clone of kopieer `ovalino-live` naar de VPS.
3. Maak een virtuele omgeving:
   ```bash
   python -m venv /opt/ovalino-live/venv
   source /opt/ovalino-live/venv/bin/activate
   ```
4. Installeer dependencies:
   ```bash
   pip install -r requirements.txt
   ```
5. Pas `config.yaml` aan met de gewenste feedabonnementen. De plannerinstellingen (`127.0.0.1:8001`) mogen niet naar `0.0.0.0` worden gewijzigd.
6. Start beide services voor tests:
   ```bash
   uvicorn ovalino_live:app --host 0.0.0.0 --port 8000
   ```
   Start in een tweede terminal ook `python planner_live.py`.

## Losse planner- en realtime-services

De realtime-daemon (`ovalino-live.service`) en reisplanner (`ovalino-planner.service`) draaien als aparte processen. De realtime-service blijft de bestaande publieke API op poort 8000 aanbieden en stuurt planner-, status- en dienstregeling-syncverzoeken door naar de planner op `127.0.0.1:8001`. WordPress hoeft daardoor geen andere URL te gebruiken en de plannerpoort hoeft niet publiek opengezet te worden.

De realtime-service abonneert alleen op de benodigde InfoPlus DAS-, DVS- en RIT-envelopes (niet op de brede `/RIG/InfoPlus`-prefix). CPU-zware feedparsing en snapshotbestand-I/O draaien in werkthreads zodat de API-eventloop beschikbaar blijft. Gewijzigde vertragingen worden atomisch naar `/var/lib/ovalino-live/ovalino_live_snapshot.json` geschreven; de planner controleert dit bestand iedere twee seconden en gebruikt de actuele records bij routeberekeningen. Beide systemd-units declareren `StateDirectory=ovalino-live`, zodat systemd de datamap met de eigenaar van de service (`www-data`) aanmaakt. De planner-API geeft vertragingen en annuleringen ook terug onder de veldnamen die de WordPress-reisplanner voor de realtime-weergave verwacht. Het snapshotbestand wordt alleen opnieuw geschreven als de gegevens veranderd zijn.

De planner bouwt de aangeleverde dienstregeling met een streaming JSON-parser op als een lokale SQLite-database. Treinritten, bushaltes-in-patronen en busritten blijven op schijf; routeaanvragen halen alleen de relevante ritten op via SQLite-indexen. De planner houdt alleen de kleinere halte-/lijnmetadata en een begrensde cache van 128 buspatronen in RAM. De SQLite-paginacache is ingesteld op 8 MiB en memory-mapping staat uit. De index wordt eerst als tijdelijk bestand opgebouwd en pas na een geslaagde import atomisch actief gemaakt. Een bestaande gzip-snapshot kan bij de eerste start automatisch naar SQLite worden omgezet.

Installeer beide units vanuit de map met de servicebestanden op de VPS:

```bash
sudo systemctl stop ovalino-live.service ovalino-planner.service
sudo cp ovalino-live.service /etc/systemd/system/ovalino-live.service
sudo cp ovalino-planner.service /etc/systemd/system/ovalino-planner.service
sudo nano /opt/ovalino-live/config.yaml
```

Controleer in `config.yaml` dat deze paden onder `general` staan:

```yaml
snapshot_path: /var/lib/ovalino-live/ovalino_live_snapshot.json
timetable_snapshot_path: /var/lib/ovalino-live/timetable_snapshot.json.gz
timetable_database_path: /var/lib/ovalino-live/timetable_snapshot.sqlite3
```

Installeer na het uploaden de bijgewerkte dependencies. Kopieer eventuele bestaande snapshots naar de nieuwe state-directory voordat de services voor het eerst starten:

```bash
sudo /opt/ovalino-live/venv/bin/pip install -r /opt/ovalino-live/requirements.txt
sudo install -d -o www-data -g www-data -m 0750 /var/lib/ovalino-live
if [ -f /opt/ovalino-live/ovalino_live_snapshot.json ]; then
  sudo cp /opt/ovalino-live/ovalino_live_snapshot.json /var/lib/ovalino-live/
  sudo chown www-data:www-data /var/lib/ovalino-live/ovalino_live_snapshot.json
fi
if [ -f /opt/ovalino-live/timetable_snapshot.json.gz ]; then
  sudo cp /opt/ovalino-live/timetable_snapshot.json.gz /var/lib/ovalino-live/
  sudo chown www-data:www-data /var/lib/ovalino-live/timetable_snapshot.json.gz
fi
sudo systemctl daemon-reload
sudo systemctl enable ovalino-live.service ovalino-planner.service
sudo systemctl restart ovalino-planner.service
sudo systemctl restart ovalino-live.service
```

De unit-limieten zijn bewust conservatief voor een VPS met 2 GiB RAM:

- Realtime: `MemoryHigh=256M`, `MemoryMax=320M`, `CPUQuota=20%`.
- Planner: `MemoryHigh=448M`, `MemoryMax=512M`, `CPUQuota=50%`.
- Swap voor beide services is uitgeschakeld. De som van de geheugenmaxima is 832 MiB en laat daarmee maximaal circa 1.2 GiB over voor Ubuntu en overige programma's; dat is geen garantie als die programma's samen meer geheugen nodig hebben. De harde limiet begrenst de planner afzonderlijk, zodat een planner-OOM niet automatisch het hele VPS-geheugen opslokt.
- CPU-quota's laten capaciteit over voor de overige programma's. De planner kan daardoor worden begrensd tot een halve core; meet de route- en importtijden op de VPS voordat je deze limiet aanpast.

De SQLite-database en tijdelijke index worden in `/var/lib/ovalino-live/` opgeslagen. Zorg dat deze map voldoende schijfruimte heeft voor zowel de actieve database als de tijdelijke database tijdens een update. Bij een mislukte indexbouw blijft de bestaande database actief. De planner is een apart proces; als die door de harde geheugenlimiet wordt gestopt, blijft de realtime-service beschikbaar en kan WordPress terugvallen op zijn lokale PHP-router. De planner start na een fout maximaal twee keer binnen tien minuten opnieuw, om een blijvende fout niet in een restart-loop te laten belanden.

Controleer na installatie beide services en de daadwerkelijke limieten:

```bash
systemctl status ovalino-live.service ovalino-planner.service --no-pager
systemctl show ovalino-live.service ovalino-planner.service -p MemoryCurrent -p MemoryPeak -p MemoryMax -p MemorySwapMax -p CPUQuotaPerSecUSec
curl http://127.0.0.1:8000/api/health
curl http://127.0.0.1:8000/api/sync/status
journalctl -u ovalino-live.service -u ovalino-planner.service --since "24 hours ago"
journalctl -k --since "24 hours ago" | grep -Ei "out of memory|oom-kill|killed process"
free -h
```

De planner logt de rekentijd van routeaanvragen; de sync-status geeft de planner-RSS en SQLite-bestandsgrootte weer. Vergelijk die met de trage frontendaanvragen en controleer of WordPress inderdaad `engine: vps` gebruikt in plaats van de PHP-fallback. `/api/plan` blijft tijdens een dienstregeling-herbouw kort HTTP 503 geven; de realtime-/health-API blijft ondertussen beschikbaar.

## WordPress-integratie

Voor WordPress zijn er twee routes:

- Pull: WP vraagt live data op bij `Ovalino Live`.
- Push: `Ovalino Live` post updates naar WordPress.

De eenvoudigste eerste stap is pull.

### Hoe dit koppelt met de bestaande plugins

De bestaande plugins gebruiken de tabel `wp_ovhi_realtime_delays` om actuele vertragingen en vervallen ritten weer te geven.

- `OV Lijn Dienstregeling` leest `delay_seconds` en `is_cancelled` uit deze tabel en toont daardoor:
  - geplande vertrektijd met een rood `+2` achter de tijd
  - doorgestreepte ritten bij `is_cancelled`
- `OV Trein Dienstregeling` gebruikt hetzelfde model en toont vertraagde vertrek- en aankomsttijden in de dienstregeling
- `Ovalino Map` maakt ook een JOIN op `ovhi_realtime_delays` en kan pop-ups bijwerken met de actuele vertraging

Omdat de WordPress-kant al werkt met deze tabel, is de snelste integratie:

1. Laat de Python-service op de VPS de NDOV-gegevens ophalen en normaliseren.
2. Haal via `/api/delays` de vertragingen op in het JSON-formaat dat de plugin verwacht.
3. Schrijf die records in `wp_ovhi_realtime_delays` via de bestaande `OV Halte Importer` realtime-import of een kleine WP-sync.

### Voorbeeldbestand voor import in OV Halte Importer

```json
[
  {
    "journey_ref": "NL:Q:12345678",
    "stop_code": "NL:Q:1001",
    "delay_seconds": 120,
    "is_cancelled": false
  },
  {
    "journey_ref": "NL:Q:12345679",
    "stop_code": "NL:Q:1001",
    "delay_seconds": 0,
    "is_cancelled": true
  }
]
```

### Handige stap-voor-stap installatie

1. Zorg dat je VPS Python 3.11+ heeft en netwerktoegang naar `pubsub.besteffort.ndovloket.nl`.
2. Plaats de `ovalino-live` map op je VPS, bijvoorbeeld `/opt/ovalino-live`.
3. Maak en activeer een virtuele omgeving:

```bash
python -m venv /opt/ovalino-live/venv
source /opt/ovalino-live/venv/bin/activate
```

4. Installeer dependencies:

```bash
pip install -r requirements.txt
```

5. Pas `config.yaml` aan. Behoud voor de gesplitste services in ieder geval de `planner`-instellingen op `127.0.0.1:8001`; stel de ZeroMQ-feeds in als volgt:

```yaml
general:
  listen_host: '0.0.0.0'
  listen_port: 8000
  data_retention_seconds: 900
  snapshot_path: '/var/lib/ovalino-live/ovalino_live_snapshot.json'
  timetable_snapshot_path: '/var/lib/ovalino-live/timetable_snapshot.json.gz'
  timetable_database_path: '/var/lib/ovalino-live/timetable_snapshot.sqlite3'
  max_timetable_compressed_bytes: 67108864
  max_timetable_uncompressed_bytes: 134217728
  snapshot_interval_seconds: 2
zero_mq:
  # Voor busdata gebruiken we KV78Turbo op poort 7817.
  bison_url: 'tcp://pubsub.besteffort.ndovloket.nl:7817'
  info_plus_url: 'tcp://pubsub.besteffort.ndovloket.nl:7664'
  bison_subscriptions:
    - '/GOVI/KV8passtimes/QBUZZ'
    - '/GOVI/KV8passtimes/EBS'
  infoplus_subscriptions:
    - '/RIG/InfoPlusDASInterface4'
    - '/RIG/InfoPlusDVSInterface4'
    - '/RIG/InfoPlusRITInterface5'
wordpress:
  enabled: false
  push_url: ''
  push_token: ''
  timeout_seconds: 10
planner:
  listen_host: '127.0.0.1'
  listen_port: 8001
  delay_refresh_seconds: 2
```

> Alleen de realtime-service luistert op `0.0.0.0`. De planner moet op `127.0.0.1` blijven luisteren en mag niet rechtstreeks vanaf internet bereikbaar zijn.

6. Start beide processen tijdens tests, elk in een eigen terminal:

```bash
source /opt/ovalino-live/venv/bin/activate
uvicorn ovalino_live:app --host 0.0.0.0 --port 8000
```

```bash
source /opt/ovalino-live/venv/bin/activate
python /opt/ovalino-live/planner_live.py
```

7. Controleer dat de services reageren:

```bash
curl http://127.0.0.1:8000/api/health
curl http://127.0.0.1:8000/api/delays?limit=10
curl http://127.0.0.1:8000/api/sync/status
```

8. Gebruik in productie beide systemd-units (`ovalino-live.service` en `ovalino-planner.service`) zoals hierboven beschreven. Open poort 8001 niet in de firewall.

### Koppeling met WordPress

- Je hoeft geen Python op de Strato shared hosting te draaien.
- De WordPress-site hoeft alleen de vertragingen te ontvangen of in te lezen.
- De simpele oplossing is om de JSON van `/api/delays` om te zetten naar het importformaat van `OV Halte Importer` en die import te gebruiken.
- Voor een automatische oplossing kun je de nieuwe automatische synchronisatie van `OV Halte Importer` gebruiken:
  - stel het `Ovalino Live endpoint` in in de plugininstellingen
  - schakel de live synchronisatie in
  - WordPress controleert dan op elke frontendpagina (maximaal eenmaal per ingestelde interval) of er nieuwe vertragingen zijn en vult `wp_ovhi_realtime_delays`
- Met deze methode worden de bestaande `OV Lijn Dienstregeling`, `OV Trein Dienstregeling` en `Ovalino Map` meteen bijgewerkt wanneer een pagina wordt geopend.

### Belangrijk om te weten

- De realtime- en planner-services draaien extern op de VPS omdat ZeroMQ op een Strato shared server meestal te onbetrouwbaar is.
- De Python-services zijn alleen nodig op de VPS; WordPress zelf blijft PHP.
- De belangrijkste sleutel voor goede matching is dat de NDOV `journey_ref` en `stop_code` overeenkomen met de waarden die in je WP-datasets staan.
- De huidige implementatie houdt vertragingen maximaal 2 uur in WordPress aan voordat oude records automatisch worden opgeruimd.
- In de huidige blueprint is er een REST API voor pull; een push-integratie naar WordPress is in de config voorbereid, maar nog niet actief in de plugin.
- Voor de huidige WordPress-configuratie hebt u geen `push_url` nodig; stel alleen het live endpoint in in de plugin.

## Parser

Deze service ondersteunt nu KV78Turbo CTX-berichten voor busdata en XML/InfoPlus-berichten voor treindata. In productie moet je de parser nog afstemmen op de daadwerkelijke NDOV-berichten en zorgen dat de juiste velden worden gebruikt voor `journey_ref`, `stop_code`, `delay_seconds` en `is_cancelled`.
