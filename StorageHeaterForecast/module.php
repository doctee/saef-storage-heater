<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Forecast.php';
require_once __DIR__ . '/../libs/ArchiveReader.php';
require_once __DIR__ . '/../libs/FireplaceLog.php';
require_once __DIR__ . '/../libs/Cooling.php';
require_once __DIR__ . '/../libs/CoolingView.php';
require_once __DIR__ . '/../libs/CoolingObservation.php';
require_once __DIR__ . '/../libs/HeatingPlan.php';
require_once __DIR__ . '/../libs/ComparisonLifecycle.php';
require_once __DIR__ . '/../libs/PlanObservation.php';
require_once __DIR__ . '/../libs/PlanView.php';
require_once __DIR__ . '/../libs/Warming.php';
require_once __DIR__ . '/../libs/WarmingWeather.php';
require_once __DIR__ . '/../libs/WarmingObservation.php';
require_once __DIR__ . '/../libs/VisitObservation.php';
require_once __DIR__ . '/../libs/WarmingView.php';
require_once __DIR__ . '/../libs/FanComparison.php';
require_once __DIR__ . '/../libs/ChargeProfile.php';
require_once __DIR__ . '/../libs/ProfileComparisonObservation.php';
require_once __DIR__ . '/../libs/FanComparisonObservation.php';
require_once __DIR__ . '/../libs/FanComparisonView.php';
require_once __DIR__ . '/../libs/saef/diagnostics/Registry.php';
require_once __DIR__ . '/../libs/saef/diagnostics/Statistics.php';
require_once __DIR__ . '/../libs/saef/diagnostics/ErrorRingBuffer.php';
require_once __DIR__ . '/../libs/saef/diagnostics/ConfigurationHash.php';

use SAEF\StorageHeater\ArchiveReader;
use SAEF\StorageHeater\Forecast;
use SAEF\StorageHeater\FireplaceLog;
use SAEF\StorageHeater\HeatingPlan;

/**
 * Observational module. Only its own variables/attributes are writable.
 * Native SDK methods below supplement this case study's incomplete analysis stubs.
 * https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/module/getmessagelist/
 *
 * @method array<int, list<int>> GetMessageList()
 * @method bool UnregisterMessage(int $senderId, int $messageId)
 */
class StorageHeaterForecast extends IPSModule
{
    use \SAEF\StorageHeater\CoolingObservation;
    use \SAEF\StorageHeater\PlanObservation;
    use \SAEF\StorageHeater\WarmingObservation;
    use \SAEF\StorageHeater\VisitObservation;
    use \SAEF\StorageHeater\FanComparisonObservation;
    use \SAEF\StorageHeater\ProfileComparisonObservation;

    public function Create(): void
    {
        parent::Create();
        $this->createCooling();
        $this->createPlan();
        $this->createWarming();
        $this->createVisits();
        $this->createFanComparison();
        $this->createProfileComparison();
        $this->RegisterPropertyBoolean('Enabled', false);
        $this->RegisterPropertyString('BindingsJSON', '{}');
        $this->RegisterPropertyString('PowerUnit', 'kW');
        $this->RegisterPropertyString('ModelJSON', '{}');
        $this->RegisterPropertyString('HistoryStart', '');
        $this->RegisterPropertyInteger('WeatherMaxAgeMinutes', 180);
        $this->RegisterPropertyInteger('SensorMaxAgeMinutes', 180);
        $this->RegisterAttributeString('Journal', '{"schema":1,"records":[]}');
        $this->RegisterAttributeString('FireplaceLog', '{"schema":1,"entries":[]}');
        $this->RegisterTimer('Observe', 0, 'SHF_Tick($_IPS["TARGET"]);');
        $this->RegisterVariableString('StatusText', 'Status', '', 10);
        $this->RegisterVariableBoolean('ForecastValid', 'Prognose gültig', '', 20);
        $this->RegisterVariableFloat('ForecastKWh', 'Erwartete Nachtladung (kWh)', '', 30);
        $this->RegisterVariableString('ForecastDate', 'Prognose ab Abend', '', 40);
        $this->RegisterVariableFloat('LastChargeKWh', 'Letzte gemessene Nachtladung (kWh)', '', 50);
        $this->RegisterVariableString('LastChargeDate', 'Nacht der Messung', '', 60);
        $this->RegisterVariableFloat('MeanAbsoluteErrorKWh', 'Mittlerer Prognosefehler (kWh)', '', 70);
        $this->RegisterVariableInteger('ScoredNights', 'Bewertete Nächte', '', 80);
        $this->RegisterVariableString('LatestRecord', 'Letzter vollständiger Datensatz (JSON)', '', 90);
        // Native lifecycle owns the objects; existing diagnostics helpers own their data contracts.
        $this->RegisterVariableString('Registry', 'Diagnose-Metadaten', '', 100);
        $this->RegisterVariableString('Errors', 'Letzte Fehler', '', 110);
        $this->RegisterVariableInteger('Runs', 'Beobachtungsläufe', '', 120);
        $this->RegisterVariableInteger('LastSuccess', 'Letzter erfolgreicher Lauf', '~UnixTimestamp', 130);
        $this->RegisterVariableString('FireplaceStatus', 'Kaminprotokoll – letzte Eingabe', '', 140);
        $this->RegisterVariableString('FireplaceEntries', 'Kamin – erfasste Starts', '', 150);
        $this->RegisterVariableString('FireplaceComparison', 'Prognosefehler nach Kamineinträgen', '', 160);
        $this->RegisterVariableInteger('FireplaceStartInput', 'Kamin angezündet am', '~UnixTimestamp', 170);
        $this->RegisterVariableInteger('FireplaceAction', 'Kaminprotokoll', [
            'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
            'DISPLAY' => 0,
            'LAYOUT' => 1,
            'OPTIONS' => Forecast::encode([
                ['Value' => 1, 'Caption' => 'Start speichern'],
                ['Value' => 2, 'Caption' => 'Start stornieren'],
            ]),
        ], 180);
        $this->EnableAction('FireplaceStartInput');
        $this->EnableAction('FireplaceAction');
        if (GetValue($this->GetIDForIdent('FireplaceStartInput')) <= 0) {
            $this->SetValue('FireplaceStartInput', intdiv($this->now(), 60) * 60);
        }
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Observe', 0);
        $this->stopPlan();
        $this->SetValue('ForecastValid', false);
        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->SetStatus(IS_INACTIVE);
            $this->SetValue('StatusText', 'Beobachtung deaktiviert');
            $this->coolingDisplay([], [], 'Beobachtung deaktiviert');
            $this->warmingDisplay([], 'Beobachtung deaktiviert');
            $this->fanComparisonDisplay([], 'Beobachtung deaktiviert');
            $this->profileComparisonDisplay([], 'Beobachtung deaktiviert');
            return;
        }
        try {
            $config = $this->configuration();
            foreach ($config['bindings'] as $id) {
                $this->RegisterReference($id);
            }
            SAEF_UpdateRegistryEntry($this->GetIDForIdent('Registry'), 'configurationHash', $config['hash']);
            SAEF_UpdateRegistryEntry($this->GetIDForIdent('Registry'), 'version', '0.14.0');
            $this->configureCooling($config);
            $this->configurePlan($config);
            $this->configureWarming($config);
            $this->configureFanComparison($config);
            $this->configureProfileComparison($config);
            $this->SetTimerInterval('Observe', 5 * 60 * 1000);
            $this->SetStatus(IS_ACTIVE);
            $this->SetValue('StatusText', 'Bereit – Prognose täglich zwischen 21:45 und 22:00 Uhr');
        } catch (Throwable $error) {
            $this->reportError($error);
        }
    }

    /** No manual force/override: never backdate a prediction after charging began. */
    public function Tick(): void
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            return;
        }
        $lock = 'StorageHeaterForecast.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) {
            return;
        }
        try {
            $config = $this->configuration();
            $now = $this->now();
            $this->observeCooling($config, $now);
            $day = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Berlin'));
            $journal = $this->journal();
            $records = $journal['records'];
            $archive = new ArchiveReader($config['bindings']['archive'], $config['historyStart']);
            // Recover yesterday after a restart; do not invent old forecasts or bulk-replay seasons.
            $yesterday = Forecast::cycle($day->modify('-1 day')->format('Y-m-d'), 'Europe/Berlin');
            if ($now >= $yesterday['end'] + 3600 && !isset($records[$yesterday['date']])) {
                $records[$yesterday['date']] = $this->emptyRecord($yesterday, $config, $now, 'not_recorded');
            }
            $cycle = Forecast::cycle($day->format('Y-m-d'), 'Europe/Berlin');
            if (!isset($records[$cycle['date']]) && $now >= $cycle['issueFrom']) {
                $record = $this->emptyRecord($cycle, $config, $now, 'missed_issue_window');
                if ($now < $cycle['start']) {
                    // A data failure is visible and retried by the next bounded timer tick.
                    $record = $this->makePrediction($record, $config, $archive, $now);
                }
                $records[$cycle['date']] = $record;
            }
            $attempts = 0;
            foreach ($records as &$record) {
                if ($record['measurement'] !== null || $now < $record['cycle']['end'] + 3600 || $attempts >= 2) {
                    continue;
                }
                ++$attempts;
                if ($now - $record['cycle']['end'] > 7 * 24 * 3600) {
                    $record['measurement'] = ['status' => 'expired_missing_data', 'settledAt' => $now];
                    continue;
                }
                try {
                    $record['measurement'] = $this->measure($record, $now);
                    unset($record['measurementError']);
                } catch (Throwable $error) {
                    $record['measurementError'] = substr($error->getMessage(), 0, 300);
                }
            }
            unset($record);
            ksort($records);
            // Rolling domain ledger: approximately thirteen months, bounded independently of diagnostics.
            while (count($records) > 400) {
                array_shift($records);
            }
            $encodedJournal = Forecast::encode(['schema' => 1, 'records' => $records]);
            if ($encodedJournal !== $this->ReadAttributeString('Journal')) {
                $this->WriteAttributeString('Journal', $encodedJournal);
            }
            $this->publish($records, $now, $config['hash']);
            SAEF_IncrementStatistic($this->GetIDForIdent('Runs'));
            SAEF_SetStatisticTimestamp($this->GetIDForIdent('LastSuccess'), $now);
            $this->SetStatus(IS_ACTIVE);
        } catch (Throwable $error) {
            $this->SetValue('ForecastValid', false);
            $this->reportError($error);
        } finally {
            if (isset($config, $now)) {
                $this->observePlan($config, $now);
                $this->observeWarming($config, $now);
                $this->observeFanComparison($config, $now);
                $this->observeProfileComparison($config, $now);
                $this->observeVisits($config, $now);
            }
            IPS_SemaphoreLeave($lock);
        }
    }

    public function GetJournalJson(): string
    {
        $journal = $this->journal();
        $log = FireplaceLog::read($this->ReadAttributeString('FireplaceLog'));
        foreach ($journal['records'] as &$record) {
            $record['fireplaceCurrentClassification'] = FireplaceLog::classify($log, $record['cycle']);
        }
        unset($record);
        return Forecast::encode($journal + ['fireplaceLog' => $log, 'fireplaceComparison' => FireplaceLog::score($journal['records'], $log)]);
    }

    public function RecordFireplaceStart(string $localDateTime): string
    {
        return $this->editFireplace($localDateTime, false);
    }

    public function CancelFireplaceStart(string $localDateTime): string
    {
        return $this->editFireplace($localDateTime, true);
    }

    /** Visualization actions edit only the module-owned fireplace log. */
    public function RequestAction($Ident, $Value): void
    {
        if ($Ident === 'FireplaceStartInput') {
            if (!is_int($Value) || $Value <= 0 || $Value > $this->now() || $Value < $this->now() - 400 * 86400) {
                throw new InvalidArgumentException('Bitte einen vergangenen Zeitpunkt innerhalb der letzten 400 Tage auswählen.');
            }
            // Selecting a date is a draft edit, never a fireplace event.
            $this->SetValue('FireplaceStartInput', $Value);
            return;
        }
        if ($Ident !== 'FireplaceAction' || !is_int($Value) || !in_array($Value, [1, 2], true)) {
            throw new InvalidArgumentException('Unbekannte Kaminprotokoll-Aktion.');
        }
        $start = GetValue($this->GetIDForIdent('FireplaceStartInput'));
        if (!is_int($start) || $start <= 0) {
            throw new RuntimeException('Bitte zuerst Datum und Uhrzeit auswählen.');
        }
        $this->editFireplace($start, $Value === 2);
        // Buttons are commands, not a persistent selected operating mode.
        $this->SetValue('FireplaceAction', 0);
    }

    private function editFireplace(string|int $localDateTime, bool $cancel): string
    {
        $lock = 'StorageHeaterForecast.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            $message = 'Bitte erneut versuchen: Protokoll wird gerade verarbeitet.';
            $this->SetValue('FireplaceStatus', $message);
            return $message;
        }
        $saved = false;
        try {
            $start = is_int($localDateTime) ? $localDateTime : FireplaceLog::localStart($localDateTime);
            $log = FireplaceLog::read($this->ReadAttributeString('FireplaceLog'));
            $log = $cancel ? FireplaceLog::cancel($log, $start, $this->now()) : FireplaceLog::record($log, $start, $this->now());
            $records = $this->journal()['records'];
            $this->WriteAttributeString('FireplaceLog', Forecast::encode($log));
            $saved = true;
            $this->publishFireplace($records, $log);
            $text = (new DateTimeImmutable('@' . $start))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
            $message = $cancel ? 'Kaminstart storniert: ' . $text : 'Kaminstart gespeichert: ' . $text;
        } catch (Throwable $error) {
            $message = ($saved ? 'Gespeichert; Anzeige konnte nicht aktualisiert werden: ' : 'Nicht gespeichert: ') . $error->getMessage();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->SetValue('FireplaceStatus', $message);
        return $message;
    }

    private function publishFireplace(array $records, array $log): void
    {
        $lines = [];
        foreach (array_reverse($log['entries']) as $entry) {
            $start = (new DateTimeImmutable('@' . $entry['startedAt']))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
            $lines[] = $start . ($entry['cancelledAt'] === null ? '' : ' (storniert)');
        }
        $this->SetValue('FireplaceEntries', implode("\n", array_slice($lines, 0, 30)));
        $groups = FireplaceLog::score($records, $log);
        $lines = [];
        foreach (['reported_start' => 'Mit gemeldetem Kaminstart', 'no_reported_start' => 'Ohne gemeldeten Kaminstart'] as $key => $label) {
            $group = $groups[$key];
            $lines[] = $label . ': ' . $group['nights'] . ' Nächte; ' . ($group['maeKwh'] === null ? 'noch kein Vergleich' : number_format($group['maeKwh'], 2, ',', '') . ' kWh mittlerer Fehler');
        }
        $this->SetValue('FireplaceComparison', implode("\n", $lines));
    }

    protected function now(): int
    {
        return time();
    }

    private function configuration(): array
    {
        if (PHP_VERSION_ID < 80200) {
            throw new RuntimeException('PHP 8.2 or newer is required.');
        }
        $b = Forecast::decode($this->ReadPropertyString('BindingsJSON'));
        $required = ['archive', 'weather', 'energy', 'power', 'outside', 'gallery', 'sofa', 'fan', 'enabled', 'reduced'];
        foreach ($required as $key) {
            if (!isset($b[$key]) || !is_int($b[$key]) || $b[$key] <= 0) {
                throw new RuntimeException('Positive configured source ID required: ' . $key);
            }
        }
        if (array_diff(array_keys($b), array_merge($required, ['presence', 'auxiliary'])) !== []) {
            throw new RuntimeException('Unknown binding key.');
        }
        foreach ($b as $key => $id) {
            if (!is_int($id) || $id <= 0) {
                throw new RuntimeException('Invalid source ID: ' . $key);
            }
            if (in_array($key, ['archive', 'weather'], true)) {
                if (!IPS_InstanceExists($id)) {
                    throw new RuntimeException('Missing source instance: ' . $key);
                }
                continue;
            }
            if (!IPS_VariableExists($id) || IPS_GetObject($id)['ParentID'] === $this->InstanceID) {
                throw new RuntimeException('Invalid external variable: ' . $key);
            }
            $boolean = in_array($key, ['fan', 'enabled', 'reduced', 'presence', 'auxiliary'], true);
            $types = $boolean ? [VARIABLETYPE_BOOLEAN] : [VARIABLETYPE_INTEGER, VARIABLETYPE_FLOAT];
            if (!in_array(IPS_GetVariable($id)['VariableType'], $types, true)) {
                throw new RuntimeException('Incompatible source type: ' . $key);
            }
        }
        if (IPS_GetInstance($b['weather'])['ModuleInfo']['ModuleID'] !== '{B52FE951-7FBE-4882-B0E6-E143E5B5F31A}' || !function_exists('OMWEATHER_GetHourlyForecastJson')) {
            throw new RuntimeException('Compatible Open-Meteo Weather module required.');
        }
        $history = DateTimeImmutable::createFromFormat('!Y-m-d', $this->ReadPropertyString('HistoryStart'), new DateTimeZone('Europe/Berlin'));
        if ($history === false || $history->format('Y-m-d') !== $this->ReadPropertyString('HistoryStart')) {
            throw new RuntimeException('HistoryStart must be a valid YYYY-MM-DD date.');
        }
        foreach (['WeatherMaxAgeMinutes', 'SensorMaxAgeMinutes'] as $property) {
            if ($this->ReadPropertyInteger($property) < 5 || $this->ReadPropertyInteger($property) > 24 * 60) {
                throw new RuntimeException('Freshness limit must be between 5 and 1440 minutes.');
            }
        }
        $model = Forecast::decode($this->ReadPropertyString('ModelJSON'));
        Forecast::validateModel($model);
        $config = ['bindings' => $b, 'model' => $model, 'historyStart' => $history->getTimestamp()];
        $unit = $this->ReadPropertyString('PowerUnit');
        // Keep the legacy kW configuration hash, including in derived comparisons.
        if (ArchiveReader::kilowattDivisor($unit) !== 1) {
            $config['powerUnit'] = $unit;
        }
        $config['hash'] = SAEF_CreateConfigurationHash($config);
        return $config;
    }

    private function emptyRecord(array $cycle, array $config, int $now, string $reason): array
    {
        return ['cycle' => $cycle, 'createdAt' => $now, 'configurationHash' => $config['hash'],
            'bindings' => $config['bindings'], 'powerUnit' => $config['powerUnit'] ?? 'kW', 'historyStart' => $config['historyStart'],
            'forecast' => null, 'forecastReason' => $reason, 'measurement' => null];
    }

    private function makePrediction(array $record, array $config, ArchiveReader $archive, int $now, array $assumptions = []): array
    {
        $b = $config['bindings'];
        $cycle = $record['cycle'];
        $cutoff = $cycle['cutoff'];
        $enabled = $assumptions['enabled'] ?? GetValue($b['enabled']);
        $reduced = $assumptions['reduced'] ?? GetValue($b['reduced']);
        $context = ['enabled' => $enabled, 'reduced' => $reduced, 'fan' => GetValue($b['fan'])];
        foreach (['presence', 'auxiliary'] as $key) {
            if (isset($b[$key])) {
                $context[$key] = GetValue($b[$key]);
            }
        }
        $record['context'] = $context;
        if (!$enabled) {
            $record['forecastReason'] = 'heating_disabled_no_prediction';
            return $record;
        }
        $freshness = [];
        foreach (['outside', 'gallery', 'sofa', 'energy'] as $key) {
            $v = IPS_GetVariable($b[$key]);
            $age = $now - $v['VariableUpdated'];
            if ($age < 0 || $age > $this->ReadPropertyInteger('SensorMaxAgeMinutes') * 60) {
                throw new RuntimeException('Source update too old: ' . $key);
            }
            $freshness[$key] = ['updatedAt' => $v['VariableUpdated'], 'value' => Forecast::number(GetValue($b[$key]), $key)];
        }
        $weatherLast = null;
        foreach (IPS_GetChildrenIDs($b['weather']) as $id) {
            if (IPS_GetObject($id)['ObjectIdent'] === 'LastSuccess' && IPS_VariableExists($id)) {
                $weatherLast = GetValue($id);
            }
        }
        if (!is_int($weatherLast) || $weatherLast > $now || $now - $weatherLast > $this->ReadPropertyInteger('WeatherMaxAgeMinutes') * 60) {
            throw new RuntimeException('Weather forecast unavailable or too old.');
        }
        $response = Forecast::decode(OMWEATHER_GetHourlyForecastJson($b['weather'], $cycle['start'], $cycle['end'] + 1, '["temperature_2m"]'));
        if (($response['success'] ?? false) !== true || !is_array($response['data']['temperature_2m'] ?? null)) {
            throw new RuntimeException('Weather API returned no usable temperature series.');
        }
        $weather = Forecast::weather($response['data']['temperature_2m'], $cycle['start'], $cycle['end']);
        $previousDate = (new DateTimeImmutable($cycle['date']))->modify('-1 day')->format('Y-m-d');
        $previous = Forecast::cycle($previousDate, 'Europe/Berlin');
        $outside = $archive->hours($b['outside'], $cutoff - 24 * 3600, $cutoff);
        $fanDuty = $archive->duty($b['fan'], $cutoff - 24 * 3600, $cutoff);
        $features = [
            'hdd_night' => max(0.0, 15 - $weather['mean']), 'reduced' => (int) $reduced,
            'hdd_reduced' => max(0.0, 15 - $weather['mean']) * (int) $reduced,
            'gallery' => array_values($archive->hours($b['gallery'], $cutoff - 3600, $cutoff))[0],
            'sofa' => array_values($archive->hours($b['sofa'], $cutoff - 3600, $cutoff))[0],
            'previous_charge' => array_sum($archive->hours($b['energy'], $previous['start'], $previous['end'], true)),
            'fan_hours' => $fanDuty['hours'],
            'outside_previous' => array_sum($outside) / count($outside),
        ];
        $operatingPlan = null;
        $planBindings = $this->planConfiguration($config);
        if ($planBindings !== null) {
            $plan = $this->readPlan($planBindings, $config, $now);
            $operatingPlan = ['plan' => $plan, 'projection' => HeatingPlan::project($plan, $cycle, $now),
                'energyEffect' => 'future_fan_and_window_heat_loss_not_calibrated'];
        }
        $issuedAt = $this->now();
        if ($issuedAt >= $cycle['start']) {
            throw new RuntimeException('Issue window ended during calculation; no forecast saved.');
        }
        $result = Forecast::predict($config['model'], $features, $issuedAt);
        if (
            $operatingPlan !== null && ($operatingPlan['projection']['fanRuntimeHours']['max'] > 0
            || ($operatingPlan['plan']['inputs']['window']['open'] ?? false))
        ) {
            $result['warnings'][] = 'future_fan_and_window_energy_effect_not_calibrated';
        }
        $record['forecast'] = $result + ['issuedAt' => $issuedAt, 'contextReadAt' => $now, 'features' => $features, 'weather' => $weather,
            'operatingPlan' => $operatingPlan, 'weatherFetchedAt' => $weatherLast, 'freshness' => $freshness, 'model' => $config['model']];
        $record['forecast']['fireplaceKnownAtIssue'] = FireplaceLog::classify(FireplaceLog::read($this->ReadAttributeString('FireplaceLog')), $cycle, $issuedAt);
        if (isset($fanDuty['duplicateRows'])) {
            $record['forecast']['fanDuplicateRows'] = $fanDuty['duplicateRows'];
        }
        if ($assumptions === [] && $issuedAt >= $cycle['issueFrom']) {
            $record['forecast']['weatherComparison'] = Forecast::weatherComparison($record['forecast']);
        }
        if ($this->now() >= $cycle['start']) {
            throw new RuntimeException('Issue window ended before saving; no forecast saved.');
        }
        $record['forecastReason'] = 'forecast_saved';
        return $record;
    }

    private function measure(array $record, int $now): array
    {
        $b = $record['bindings'];
        $cycle = $record['cycle'];
        $archive = new ArchiveReader($b['archive'], $record['historyStart']);
        $energy = $archive->hours($b['energy'], $cycle['start'], $cycle['end'], true);
        $power = $archive->powerHours($b['power'], $cycle['start'], $cycle['end'], $record['powerUnit'] ?? 'kW');
        $states = [];
        foreach (['enabled', 'reduced', 'fan', 'auxiliary', 'presence'] as $key) {
            if (isset($b[$key])) {
                $states[$key] = $archive->duty($b[$key], $cycle['start'], $cycle['end']);
            }
        }
        $changes = 0;
        foreach (['enabled', 'reduced'] as $key) {
            $from = $record['forecast']['issuedAt'] ?? $cycle['start'];
            $changes += $archive->duty($b[$key], $from, $cycle['end'])['changes'];
        }
        $charge = array_sum($energy);
        $difference = abs($charge - array_sum($power));
        $diagnostics = [];
        if ($record['forecast'] !== null) {
            $candidate = $record['forecast']['weatherComparison'] ?? null;
            if (($candidate['status'] ?? null) === 'saved') {
                $diagnostics['weatherComparison'] = ['errorKwh' => $candidate['kwh'] - $charge];
            }
            try {
                $outside = $archive->hours($b['outside'], $cycle['start'], $cycle['end']);
                $actualMean = array_sum($outside) / count($outside);
                if (isset($diagnostics['weatherComparison'])) {
                    $diagnostics['weatherComparison']['errorKelvin'] = $candidate['mean'] - $actualMean;
                }
                $diagnostics['weather'] = ['measuredMean' => $actualMean,
                    'forecastMean' => $record['forecast']['weather']['mean'],
                    'errorKelvin' => $record['forecast']['weather']['mean'] - $actualMean,
                    'source' => $b['outside'], 'from' => $cycle['start'], 'until' => $cycle['end'],
                    'measuredAt' => $now, 'correctionApplied' => false];
            } catch (Throwable $e) {
                $diagnostics['weatherError'] = substr($e->getMessage(), 0, 160);
            }
            $window = $record['forecast']['operatingPlan']['plan']['inputs']['window'] ?? null;
            if ($window !== null) {
                try {
                    $diagnostics['window'] = $this->measureWindow($archive, $window, $cycle['start'], $cycle['end']);
                } catch (Throwable $e) {
                    $diagnostics['windowError'] = substr($e->getMessage(), 0, 160);
                }
            }
        }
        return ['status' => 'complete', 'settledAt' => $now, 'kwh' => $charge, 'diagnostics' => $diagnostics,
            'warnings' => $difference > max(0.5, $charge * 0.05) ? ['energy_power_mismatch'] : [],
            'powerIntegralKwh' => array_sum($power), 'energyHours' => $energy, 'powerHoursKw' => $power,
            'states' => $states, 'controlChangesAfterIssue' => $changes,
            'errorKwh' => $record['forecast'] === null ? null : $record['forecast']['kwh'] - $charge];
    }

    private function journal(): array
    {
        $journal = Forecast::decode($this->ReadAttributeString('Journal'));
        if (($journal['schema'] ?? null) !== 1 || !is_array($journal['records'] ?? null) || count($journal['records']) > 400) {
            throw new RuntimeException('Invalid journal; restore a verified backup.');
        }
        foreach ($journal['records'] as $date => $record) {
            if (!is_array($record) || ($record['cycle']['date'] ?? null) !== $date || !array_key_exists('forecast', $record) || !array_key_exists('measurement', $record)) {
                throw new RuntimeException('Corrupt journal record.');
            }
        }
        return $journal;
    }

    private function publish(array $records, int $now, string $hash): void
    {
        $this->publishFireplace($records, FireplaceLog::read($this->ReadAttributeString('FireplaceLog')));
        $valid = false;
        $errors = [];
        $pending = 0;
        $warnings = [];
        $lastMeasurement = null;
        foreach ($records as $record) {
            if (($record['measurement']['status'] ?? '') === 'complete') {
                $lastMeasurement = $record;
                if ($record['measurement']['errorKwh'] !== null) {
                    $errors[] = abs($record['measurement']['errorKwh']);
                }
            }
            $pending += isset($record['measurementError']) ? 1 : 0;
            if ($record['forecast'] !== null && $record['configurationHash'] === $hash && $now < $record['cycle']['end']) {
                $valid = true;
                $this->SetValue('ForecastKWh', $record['forecast']['kwh']);
                $this->SetValue('ForecastDate', $record['cycle']['date']);
                $warnings = $record['forecast']['warnings'];
            }
        }
        if ($lastMeasurement !== null) {
            $this->SetValue('LastChargeKWh', $lastMeasurement['measurement']['kwh']);
            $this->SetValue('LastChargeDate', $lastMeasurement['cycle']['date']);
            $this->SetValue('LatestRecord', Forecast::encode($lastMeasurement));
        }
        $this->SetValue('ForecastValid', $valid);
        $this->SetValue('ScoredNights', count($errors));
        $this->SetValue('MeanAbsoluteErrorKWh', $errors === [] ? 0.0 : array_sum($errors) / count($errors));
        $status = $valid ? 'Nachtprognose gespeichert; bisherige Schaltzustände vorausgesetzt' : 'Keine aktuelle Nachtprognose; nächstes Zeitfenster 21:45–22:00';
        if ($pending > 0) {
            $status .= '; ' . $pending . ' Messungen warten auf vollständige Archivdaten';
        }
        if ($warnings !== []) {
            $status .= '; außerhalb des Trainingsbereichs: ' . implode(', ', $warnings);
        }
        $this->SetValue('StatusText', $status);
    }

    private function reportError(Throwable $error): void
    {
        $message = substr($error->getMessage(), 0, 300);
        $this->SetStatus(201);
        $this->SetValue('StatusText', 'Daten/Konfiguration prüfen: ' . $message);
        SAEF_AppendErrorRingBufferEntry($this->GetIDForIdent('Errors'), $message, 20);
    }
}
