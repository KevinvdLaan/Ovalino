import importlib.util
import logging.handlers
import os
import sys
import types
import unittest
from datetime import datetime, timedelta
from unittest import mock
import xml.etree.ElementTree as ET


def load_daemon_module():
    sys.modules.setdefault('zmq', types.ModuleType('zmq'))

    mysql_module = types.ModuleType('mysql')
    mysql_module.__path__ = []
    connector_module = types.ModuleType('mysql.connector')
    connector_module.connect = lambda **kwargs: None
    mysql_module.connector = connector_module
    sys.modules.setdefault('mysql', mysql_module)
    sys.modules.setdefault('mysql.connector', connector_module)

    daemon_path = os.path.join(os.path.dirname(__file__), 'ov-realtime-daemon.py')
    spec = importlib.util.spec_from_file_location('ov_realtime_daemon_for_test', daemon_path)
    module = importlib.util.module_from_spec(spec)
    original_stdout = sys.stdout
    original_stderr = sys.stderr
    try:
        with mock.patch.object(logging.handlers, 'RotatingFileHandler', side_effect=OSError('disable test file logging')):
            spec.loader.exec_module(module)
    finally:
        sys.stdout = original_stdout
        sys.stderr = original_stderr
    return module


DAEMON = load_daemon_module()


class FakeDatabase:
    def __init__(self):
        self.compositions = []

    def replace_train_compositions(self, service_date, train_number, station_compositions):
        self.compositions.append((service_date, train_number, station_compositions))


class FakeNormalizer:
    def __init__(self):
        self.entries = []

    def buffer_entry(self, *args, **kwargs):
        self.entries.append((args, kwargs))


class InfoPlusCompositionTests(unittest.TestCase):
    def test_extracts_ordered_parts_and_accessibility(self):
        station = ET.fromstring(
            '<LogischeRitDeelStation xmlns="urn:ndov">'
            '<MaterieelDeel>'
            '<MaterieelDeelID>ICNG-2</MaterieelDeelID>'
            '<MaterieelDeelSoort>ICNG</MaterieelDeelSoort>'
            '<MaterieelNummer>3202</MaterieelNummer>'
            '<MaterieelDeelVolgordeVertrek>2</MaterieelDeelVolgordeVertrek>'
            '<MaterieelDeelToegankelijk>J</MaterieelDeelToegankelijk>'
            '</MaterieelDeel>'
            '<MaterieelDeel>'
            '<MaterieelDeelID>ICNG-1</MaterieelDeelID>'
            '<MaterieelDeelSoort>ICNG</MaterieelDeelSoort>'
            '<MaterieelNummer>3201</MaterieelNummer>'
            '<MaterieelDeelVolgordeVertrek>1</MaterieelDeelVolgordeVertrek>'
            '<MaterieelDeelToegankelijk>N</MaterieelDeelToegankelijk>'
            '</MaterieelDeel>'
            '</LogischeRitDeelStation>'
        )

        parts = DAEMON.extract_train_material_parts(station)

        self.assertEqual([part['number'] for part in parts], ['3201', '3202'])
        self.assertEqual([part['accessible'] for part in parts], ['N', 'J'])

    def test_ritinfo_saves_composition_by_service_train_and_station(self):
        database = FakeDatabase()
        subscriber = DAEMON.InfoPlusSubscriber('unused', database, FakeNormalizer())
        rit_info = ET.fromstring(
            '<RitInfo>'
            '<TreinNummer>300580</TreinNummer>'
            '<TreinDatum>2026-11-29</TreinDatum>'
            '<LogischeRit><LogischeRitDeel>'
            '<LogischeRitDeelStation><Station><StationCode>GN</StationCode></Station>'
            '<MaterieelDeel><MaterieelDeelID>NS-ICNG-1</MaterieelDeelID>'
            '<MaterieelDeelSoort>ICNG</MaterieelDeelSoort>'
            '<MaterieelNummer>3201</MaterieelNummer>'
            '<MaterieelDeelToegankelijk>J</MaterieelDeelToegankelijk>'
            '</MaterieelDeel></LogischeRitDeelStation>'
            '</LogischeRitDeel></LogischeRit>'
            '</RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        self.assertEqual(len(database.compositions), 1)
        service_date, train_number, stations = database.compositions[0]
        self.assertEqual(service_date, '2026-11-29')
        self.assertEqual(train_number, '300580')
        self.assertEqual(stations[0][0], 'gn')
        self.assertEqual(stations[0][1]['units'][0]['number'], '3201')

    def test_ritinfo_replaces_old_composition_when_material_is_missing(self):
        database = FakeDatabase()
        subscriber = DAEMON.InfoPlusSubscriber('unused', database, FakeNormalizer())
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>580</TreinNummer><TreinDatum>2026-11-29</TreinDatum>'
            '<LogischeRit><LogischeRitDeel><LogischeRitDeelStation>'
            '<Station><StationCode>GN</StationCode></Station>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        self.assertEqual(
            database.compositions,
            [('2026-11-29', '580', [('gn', {
                'units': [],
                'train_type': '',
                'train_type_code': '',
                'line_code': '',
            })])],
        )

    def test_ritinfo_only_marks_wt24_as_a_separate_extra_train(self):
        for change_code, expected_train_number, expected_extra in (
            ('24', '300580', True),
            ('38', '580', False),
        ):
            with self.subTest(change_code=change_code):
                normalizer = FakeNormalizer()
                subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
                change = '<Wijziging><WijzigingType>' + change_code + '</WijzigingType></Wijziging>'
                logical_change = change if change_code == '24' else ''
                station_change = change if change_code == '38' else ''
                train_number = '300580' if change_code == '24' else '580'
                rit_info = ET.fromstring(
                    '<RitInfo><TreinNummer>' + train_number + '</TreinNummer><TreinDatum>2026-11-29</TreinDatum>'
                    '<LogischeRit>' + logical_change +
                    '<LogischeRitDeel><LogischeRitDeelStation>'
                    '<Station><StationCode>GN</StationCode></Station>' + station_change +
                    '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
                )

                subscriber.process_rit_info(rit_info)

                self.assertEqual(normalizer.entries[0][0][0], expected_train_number)
                self.assertEqual(normalizer.entries[0][1]['is_extra_train'], expected_extra)

    def test_ritinfo_uses_actual_stop_and_each_logical_part_train_number(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>876</TreinNummer><TreinDatum>2099-12-04</TreinDatum>'
            '<LogischeRit><LogischeRitNummer>876</LogischeRitNummer>'
            '<LogischeRitDeel><LogischeRitDeelNummer>876</LogischeRitDeelNummer>'
            '<Wijziging><WijzigingType>25</WijzigingType></Wijziging>'
            '<LogischeRitDeelStation><Station><StationCode>LE</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">N</Stopt><Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation></LogischeRitDeel>'
            '<LogischeRitDeel><LogischeRitDeelNummer>300876</LogischeRitDeelNummer>'
            '<Wijziging><WijzigingType>24</WijzigingType></Wijziging>'
            '<LogischeRitDeelStation><Station><StationCode>ALM</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">J</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">2099-12-04T20:32:00+01:00</VertrekTijd>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        self.assertEqual(len(normalizer.entries), 2)
        first_args, first_kwargs = normalizer.entries[0]
        self.assertEqual(first_args[0], '876')
        self.assertFalse(first_args[3])
        self.assertFalse(first_kwargs['arrival_cancelled'])
        self.assertFalse(first_kwargs['departure_cancelled'])
        extra_args, extra_kwargs = normalizer.entries[1]
        self.assertEqual(extra_args[0], '300876')
        self.assertEqual(extra_args[4], '2099-12-04 20:32:00')
        self.assertTrue(extra_kwargs['is_extra_train'])

    def test_run_cancellation_applies_only_after_actual_shortened_endpoint(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>876</TreinNummer><TreinDatum>2099-12-04</TreinDatum>'
            '<LogischeRit><Wijziging><WijzigingType>25</WijzigingType></Wijziging>'
            '<LogischeRitDeel><LogischeRitDeelNummer>876</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>ZW</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>LE</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">N</Stopt>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>ALM</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt>'
            '</LogischeRitDeelStation></LogischeRitDeel>'
            '<LogischeRitDeel><LogischeRitDeelNummer>300876</LogischeRitDeelNummer>'
            '<Wijziging><WijzigingType>24</WijzigingType></Wijziging>'
            '<LogischeRitDeelStation><Station><StationCode>ALM</StationCode></Station>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        by_train_and_station = {
            (args[0], args[1]): (args, kwargs)
            for args, kwargs in normalizer.entries
        }
        self.assertFalse(by_train_and_station[('876', 'zw')][0][3])
        self.assertTrue(by_train_and_station[('876', 'le')][0][3])
        self.assertTrue(by_train_and_station[('876', 'alm')][0][3])
        self.assertFalse(by_train_and_station[('300876', 'alm')][0][3])
        self.assertTrue(by_train_and_station[('300876', 'alm')][1]['is_extra_train'])

    def test_parent_extra_marker_does_not_hide_original_cancellation_or_cancel_replacement(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>9064</TreinNummer><TreinDatum>2099-12-04</TreinDatum>'
            '<LogischeRit><Wijziging><WijzigingType>24</WijzigingType></Wijziging>'
            '<Wijziging><WijzigingType>25</WijzigingType></Wijziging>'
            '<LogischeRitDeel><LogischeRitDeelNummer>9064</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>AKR</StationCode></Station>'
            '<Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>WOL</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt>'
            '</LogischeRitDeelStation></LogischeRitDeel>'
            '<LogischeRitDeel><LogischeRitDeelNummer>309064</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>STW</StationCode></Station>'
            '<Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>WOL</StationCode></Station>'
            '<Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        by_train_and_station = {
            (args[0], args[1]): (args, kwargs)
            for args, kwargs in normalizer.entries
        }
        original_endpoint = by_train_and_station[('9064', 'akr')]
        self.assertFalse(original_endpoint[0][3])
        self.assertFalse(original_endpoint[1]['is_extra_train'])
        original_cancelled_stop = by_train_and_station[('9064', 'wol')]
        self.assertTrue(original_cancelled_stop[0][3])
        self.assertEqual(original_cancelled_stop[1]['change_type'], 25)
        self.assertFalse(original_cancelled_stop[1]['is_extra_train'])
        for station in ('stw', 'wol'):
            replacement_stop = by_train_and_station[('309064', station)]
            self.assertFalse(replacement_stop[0][3])
            self.assertTrue(replacement_stop[1]['is_extra_train'])

    def test_completed_cancelled_stop_is_still_refreshed_for_timetable(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        past_time = (datetime.now(DAEMON.AMSTERDAM_TZ) - timedelta(hours=1)).replace(microsecond=0)
        formatted_past_time = past_time.isoformat()
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>9064</TreinNummer><TreinDatum>' + past_time.strftime('%Y-%m-%d') + '</TreinDatum>'
            '<LogischeRit><Wijziging><WijzigingType>25</WijzigingType></Wijziging>'
            '<LogischeRitDeel><LogischeRitDeelNummer>9064</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>WOL</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">N</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">' + formatted_past_time + '</VertrekTijd>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        args, kwargs = normalizer.entries[0]
        self.assertTrue(args[3])
        self.assertEqual(args[2], 0)
        self.assertEqual(args[4], past_time.strftime('%Y-%m-%d %H:%M:%S'))
        self.assertEqual(kwargs['change_type'], 25)

    def test_replacement_part_starts_at_first_actual_stop_and_ignores_original_cancellation(self):
        normalizer = FakeNormalizer()
        database = FakeDatabase()
        subscriber = DAEMON.InfoPlusSubscriber('unused', database, normalizer)
        rit_info = ET.fromstring(
            '<RitInfo><TreinNummer>9064</TreinNummer><TreinDatum>2099-12-04</TreinDatum>'
            '<LogischeRit><Wijziging><WijzigingType>25</WijzigingType></Wijziging>'
            '<LogischeRitDeel><LogischeRitDeelNummer>9064</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>AKR</StationCode></Station>'
            '<Stopt InfoStatus="Actueel">J</Stopt>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>WOL</StationCode></Station>'
            '</LogischeRitDeelStation></LogischeRitDeel>'
            '<LogischeRitDeel><LogischeRitDeelNummer>309064</LogischeRitDeelNummer>'
            '<LogischeRitDeelStation><Station><StationCode>ZW</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">N</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">2099-12-04T17:01:00+01:00</VertrekTijd>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>AKR</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">N</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">2099-12-04T17:38:00+01:00</VertrekTijd>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>STW</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt><Stopt InfoStatus="Actueel">J</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">2099-12-04T17:47:00+01:00</VertrekTijd>'
            '</LogischeRitDeelStation>'
            '<LogischeRitDeelStation><Station><StationCode>WOL</StationCode></Station>'
            '<Stopt InfoStatus="Gepland">J</Stopt>'
            '<VertrekTijd InfoStatus="Gepland">2099-12-04T18:02:00+01:00</VertrekTijd>'
            '</LogischeRitDeelStation></LogischeRitDeel></LogischeRit></RitInfo>'
        )

        subscriber.process_rit_info(rit_info)

        by_train_and_station = {
            (args[0], args[1]): (args, kwargs)
            for args, kwargs in normalizer.entries
        }
        self.assertFalse(by_train_and_station[('9064', 'akr')][0][3])
        self.assertTrue(by_train_and_station[('9064', 'wol')][0][3])
        for station in ('zw', 'akr'):
            skipped_args, skipped_kwargs = by_train_and_station[('309064', station)]
            self.assertFalse(skipped_args[3])
            self.assertIsNone(skipped_args[4])
            self.assertTrue(skipped_kwargs['is_extra_train'])
        self.assertFalse(by_train_and_station[('309064', 'stw')][0][3])
        self.assertFalse(by_train_and_station[('309064', 'wol')][0][3])
        self.assertTrue(by_train_and_station[('309064', 'stw')][1]['is_extra_train'])
        extra_compositions = next(
            stations for service_date, train_number, stations in database.compositions
            if train_number == '309064'
        )
        self.assertEqual([station for station, _ in extra_compositions], ['stw', 'wol'])

    def test_dvs_extra_train_code_is_not_overridden_by_info_status(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        dvs = ET.fromstring(
            '<DVS><RitStation><StationCode>GN</StationCode></RitStation>'
            '<Trein><TreinNummer>300580</TreinNummer>'
            '<VertrekTijd InfoStatus="Gepland">2099-01-01T10:00:00+01:00</VertrekTijd>'
            '<Wijziging><WijzigingType>24</WijzigingType></Wijziging>'
            '</Trein></DVS>'
        )

        subscriber.process_dvs(dvs)

        self.assertEqual(len(normalizer.entries), 1)
        self.assertEqual(normalizer.entries[0][1]['change_type'], 24)
        self.assertTrue(normalizer.entries[0][1]['is_extra_train'])

    def test_dvs_prefers_extra_train_number_over_base_number(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        dvs = ET.fromstring(
            '<DVS><RitStation><StationCode>GN</StationCode></RitStation>'
            '<Trein><TreinNummer>9064</TreinNummer><RitId>309064</RitId>'
            '<VertrekTijd InfoStatus="Gepland">2099-01-01T10:00:00+01:00</VertrekTijd>'
            '<ExacteVertrekVertraging>PT5M</ExacteVertrekVertraging>'
            '</Trein></DVS>'
        )

        subscriber.process_dvs(dvs)

        self.assertEqual(len(normalizer.entries), 1)
        self.assertEqual(normalizer.entries[0][0][0], '309064')
        self.assertEqual(normalizer.entries[0][0][2], 300)
        self.assertTrue(normalizer.entries[0][1]['is_extra_train'])

    def test_dvs_wt24_does_not_turn_a_regular_train_into_an_extra_train(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        dvs = ET.fromstring(
            '<DVS><RitStation><StationCode>GN</StationCode></RitStation>'
            '<Trein><TreinNummer>580</TreinNummer>'
            '<VertrekTijd InfoStatus="Gepland">2099-01-01T10:00:00+01:00</VertrekTijd>'
            '<Wijziging><WijzigingType>24</WijzigingType></Wijziging>'
            '</Trein></DVS>'
        )

        subscriber.process_dvs(dvs)

        self.assertFalse(normalizer.entries[0][1]['is_extra_train'])

    def test_dvs_extra_stop_change_is_not_flagged_as_extra_train(self):
        normalizer = FakeNormalizer()
        subscriber = DAEMON.InfoPlusSubscriber('unused', FakeDatabase(), normalizer)
        dvs = ET.fromstring(
            '<DVS><RitStation><StationCode>GN</StationCode></RitStation>'
            '<Trein><TreinNummer>580</TreinNummer>'
            '<VertrekTijd InfoStatus="Gepland">2099-01-01T10:00:00+01:00</VertrekTijd>'
            '<Wijziging><WijzigingType>38</WijzigingType></Wijziging>'
            '</Trein></DVS>'
        )

        subscriber.process_dvs(dvs)

        self.assertEqual(normalizer.entries[0][1]['change_type'], 38)
        self.assertFalse(normalizer.entries[0][1]['is_extra_train'])


if __name__ == '__main__':
    unittest.main()
