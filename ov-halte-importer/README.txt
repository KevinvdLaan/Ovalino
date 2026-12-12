OV Halte Importer

Installatie
1. Plaats de map `ov-halte-importer` in `wp-content/plugins/`.
2. Activeer de plugin in WordPress.
3. Ga in wp-admin naar `Gereedschap > OV Halte Importer`.
4. Upload:
   - `ExportCHB_....xml.gz`
   - `PassengerStopAssignmentExportCHB_....xml.gz`
   - `NeTEx_....xml.gz`

Shortcodes
- `[ov_halte stopplace="NL:S:10006870"]`
- `[ov_halte quay="NL:Q:10006870"]`
- `[ov_halte user_stop="10006870"]`
- `[ov_halte user_stops="10006870,10006880"]`
- `[ov_halte quay="NL:Q:10006870,NL:Q:10006880"]`
- `[ov_halte stopplace="NL:S:10006870" departures_url="https://voorbeeld.nl/vertrektijden"]`
- `[ov_halte stopplace="NL:S:10006870" schedule_url="https://www.ovnieuwsuitgroningen.nl/dienstregeling/"]`

Opmerkingen
- De import vanaf de SFTP-server wordt in stappen uitgevoerd, met ieder NeTEx-bestand in een afzonderlijk verzoek. De voortgang verschijnt in wp-admin; je kunt later terugkomen om een lopende import te hervatten. Verwijder of vervang de bronbestanden niet zolang de import loopt.
- De plugin verwijdert oude datasetbestanden volledig bij een nieuwe import.
- Lijnkleuren en tekstkleuren worden uit NeTEx gebruikt als die aanwezig zijn.
- Ovalino Map importeert en toont bus- en veerbootroutegeometrie uit NeTEx wanneer een Route de volledige reeks RouteLink-verwijzingen en RouteLink-coördinaten bevat. Routes zonder volledige geometrie worden niet getekend; er wordt geen rechte-lijnfallback gebruikt.
- Treinroutegeometrie op Ovalino Map wordt server-side opgehaald via de NS SpoorKaart-API. Daarvoor gebruikt de kaart de bestaande NS API-sleutelinstelling; het abonnement moet toegang tot de SpoorKaart-API bevatten. De sleutel wordt niet naar de browser gestuurd.
- De CHB-import slaat abri, fietsparkeren en rolstoeltoegankelijkheid per perron op voor Ovalino Map. Treinstations gebruiken het attribuut `TGST` uit `stationattributes.dat` en `attributesonstation.dat`. De meegeleverde CHB- en stationsbestanden bevatten geen toiletgegevens; een toileticoon verschijnt alleen wanneer een bronbestand die expliciet aanlevert.
- Zonder lijnkleur gebruikt de plugin `#861121`.
- Meerdere codes in een shortcode worden samengevoegd en dubbele regels worden verwijderd.
- Elke lijn wordt op de frontend op een eigen regel getoond.
- Per lijnrichting wordt automatisch de ritgewogen hoofdbestemming van de actuele OV-dag getoond. De OV-dag loopt van 04:00 tot 03:59.
- Via-teksten in bestemmingen worden automatisch opgeschoond, bijvoorbeeld `Paddepoel via Hoofdstation` wordt `Paddepoel`.
- Als de NeTEx-data geldige dienstregelinginformatie bevat, toont de shortcode per lijnrichting de twee eerstvolgende geplande vertrektijden achter de bestemming, bijvoorbeeld `Hoofdstation: 12:34 - 12:49`.
- Het lijnnummer en de bestemming linken standaard naar `/dienstregeling/` met de juiste lijn, richting en actuele OV-dagdatum. Gebruik eventueel `schedule_url` als de dienstregelingpagina een andere URL heeft.
- Vertrektijden worden alleen getoond binnen de huidige OV-dag. Die loopt van 04:00 tot 03:59, zodat ritten pas over meerdere dagen niet alvast op de frontend verschijnen.
- Na deze update moeten de datasets opnieuw worden geimporteerd zodat de nieuwe bestemming- en dienstregelingstabellen worden gevuld.
- Vanaf versie 1.2.3 worden ook uitstaphaltes in de stop-offsets opgeslagen. Actuele vertrektijden blijven alleen instaphaltes gebruiken.
- Exacte vertrek-URL's worden niet uit de meegeleverde XML-bestanden gehaald; gebruik daarvoor eventueel `departures_url`.
- Als InfoPlus RITinfo materieeldelen voor een trein publiceert, worden de samenstelling en toegankelijkheidsstatus per treindatum, treinnummer en halte opgeslagen en bij actuele treinvertrekken getoond. De weergave is een schematische illustratie met de gemelde materieelsoort en nummers; InfoPlus levert in deze berichten geen zitplaatsaantallen, actuele bezettingsinformatie of afbeeldings-URL's.
- Een vervangende trein met een NS-prefixnummer (zoals 300730 of 307010) wordt als afzonderlijke extra trein opgeslagen, ook als het stationsevent niet expliciet WT=24 vermeldt. Het prefixnummer wordt naar het oorspronkelijke treinnummer teruggekoppeld voor de juiste verbinding (300730 -> 730, 307010 -> 7010), maar blijft als eigen ritnummer zichtbaar in de extra-treinweergave. Realtimevertragingen van die vervangende trein worden niet als vertraging op de oorspronkelijke rit toegepast. WT=24 blijft eveneens een expliciete markering voor een extra trein; stationwijzigingen zoals WT=38 blijven bij de bestaande trein-/halteverwerking. Een geplande `Stopt=N` voor een bijzondere stop wordt niet als actuele annulering geïnterpreteerd; alleen expliciet actuele `Stopt=N` of WT=25/32/39/44 veroorzaakt een gedeeltelijke/volledige cancelstatus. WT=32 annuleert alleen het vertrek en WT=39 alleen de aankomst; die expliciete eventstatus gaat vóór een generieke `Stopt=N`. WT=25/44 en `Stopt=N` zonder event-specifieke WT annuleren de volledige halte. In OV Trein Dienstregeling worden WT=34 (ritverkorting) en een halte met een niet-vervallen aankomst maar wel vervallen vertrek als eindpunt van de oorspronkelijke rit geïnterpreteerd: die halte blijft rijden en de daaropvolgende haltes worden als vervallen weergegeven.
- De realtime-daemon normaliseert WT=25/32/39/44 naar prioriteitscode WT=62. De dienstregeling- en kaartweergave herkennen WT=62 daarom ook als een annulering en behouden de bijbehorende `is_cancelled`-status uit de realtime-tabel.
- De realtime-daemon schrijft deze gegevens naar `ovhi_train_compositions`. Elke nacht rond 04:00 worden realtimegegevens en samenstellingen van oudere dienstregelingsdagen verwijderd. De lopende nachtdienst blijft behouden; realtime vertragingen ouder dan twee uur worden daarnaast elke vijf minuten verwijderd.

Google Analytics 4
- Als `gtag` beschikbaar is, sturen de OV-dienstregelingplugins en Ovalino Map de events direct naar de GA4-property van Site Kit. Als `gtag` ontbreekt, worden ze als events met parameters naar `dataLayer` gestuurd. Er wordt geen aparte property of extra Analytics-snippet toegevoegd.
- Gebruik je GTM voor GA4, maak dan in GTM Custom Event-triggers voor de eventnamen hieronder en koppel die aan GA4 Event-tags. Maak zo nodig Data Layer Variables aan met dezelfde namen als de eventparameters om ze naar GA4 door te sturen.
- Events: `schedule_search`, `schedule_direction_change`, `schedule_print`, `schedule_stop_click`, `departure_schedule_click`, `actual_departures_click`, `map_line_click` en `map_departure_click`.
- De events bevatten waar van toepassing `transit_product`, `line_or_connection`, `direction`, `service_date`, `route`, `stop_name`, `destination`, `transport_mode`, `trip_number` en `departure_time`. De kaart-events voor een specifieke rit bevatten ook de halte en het ritnummer (trein- of busritnummer, indien beschikbaar).
- Registreer de gewenste parameters in GA4 onder Beheerder > Aangepaste definities als dimensies op gebeurtenisniveau om ze in rapporten en verkenningen te kunnen gebruiken. Realtime/DebugView kan gebruikt worden om de events te controleren.
