<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/VcontrolClient.php';
require_once __DIR__ . '/../libs/ValueParser.php';
require_once __DIR__ . '/../libs/OilEstimator.php';
require_once __DIR__ . '/../libs/ScheduleFormatter.php';

/**
 * Reads a Viessmann oil boiler through vcontrold (Optolink) and publishes the values.
 *
 * READ ONLY: the module only ever sends "get" commands. It has no action handler and
 * none of its variables can be switched.
 */
class OilBurner extends IPSModule
{
    private const ARCHIVE_MODULE_ID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const TIME_BUDGET_SECONDS = 8.0;
    private const AGGREGATION_STANDARD = 0;
    private const AGGREGATION_COUNTER = 1;
    private const SENSOR_INVALID_FROM = 3276.0; // the controller reports 3276.7 for "no sensor"

    private const TASK_FAST = 'fast';
    private const TASK_SLOW = 'slow';
    private const TASK_SCHEDULES = 'schedules';

    private const DAYS = [
        'Mon' => 'Mo', 'Tue' => 'Di', 'Wed' => 'Mi', 'Thu' => 'Do', 'Fri' => 'Fr', 'Sat' => 'Sa', 'Sun' => 'So',
    ];
    private const CIRCUITS = [
        'heating1' => 'M1', 'heating2' => 'M2', 'dhw' => 'WW', 'circulation' => 'Zirku',
    ];
    private const ERROR_ENTRIES = 10;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 3002);
        $this->RegisterPropertyInteger('FastSeconds', 15);
        $this->RegisterPropertyInteger('SlowMinutes', 30);
        $this->RegisterPropertyInteger('ScheduleMinutes', 60);
        $this->RegisterPropertyFloat('TemperatureDeadband', 0.3);
        $this->RegisterPropertyFloat('PowerDeadband', 1.0);
        $this->RegisterPropertyFloat('HoursDeadband', 0.02);
        $this->RegisterPropertyFloat('OilDeadband', 0.1);
        $this->RegisterPropertyFloat('FlowStage1', 0.0);
        $this->RegisterPropertyFloat('FlowStage2', 0.0);
        $this->RegisterPropertyBoolean('Stage2InStage1', false);
        $this->RegisterPropertyBoolean('UseCircuit2', false);
        $this->RegisterPropertyBoolean('ConfigureArchive', true);

        $this->RegisterAttributeString('EstimatorState', '');
        $this->RegisterAttributeFloat('OilAccumulated', 0.0);
        $this->RegisterAttributeString('OilPeriods', '');
        $this->RegisterAttributeString('PendingTask', '');
        $this->RegisterAttributeInteger('LastSlowRun', 0);
        $this->RegisterAttributeInteger('LastScheduleRun', 0);

        $this->RegisterTimer('Poll', 0, 'OBR_Poll($_IPS[\'TARGET\']);');

        $this->EnsureProfile('OilBurner.Percent', VARIABLETYPE_FLOAT, ' %', 0, 0.0, 100.0);
        $this->EnsureProfile('OilBurner.Hours', VARIABLETYPE_FLOAT, ' h', 2, 0.0, 0.0);
        $this->EnsureProfile('OilBurner.Liters', VARIABLETYPE_FLOAT, ' l', 1, 0.0, 0.0);
        $this->EnsureProfile('OilBurner.Curve', VARIABLETYPE_FLOAT, '', 1, 0.0, 0.0);
        $this->EnsureProfile('OilBurner.Count', VARIABLETYPE_INTEGER, '', 0, 0.0, 0.0);
        $this->EnsureProfile('OilBurner.OnOff', VARIABLETYPE_BOOLEAN, '', 0, 0.0, 0.0, [[false, 'Off', '', -1], [true, 'On', '', 0x00AA00]]);
        $this->EnsureProfile('OilBurner.Fault', VARIABLETYPE_BOOLEAN, '', 0, 0.0, 0.0, [[false, 'OK', '', -1], [true, 'Fault', '', 0xFF0000]]);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach ($this->Definitions('', true) as $d) {
            if ($d['active']) {
                $this->RegisterTyped($d['ident'], $d['caption'], $d['type'], $d['profile'], $d['pos']);
            } else {
                $this->UnregisterVariable($d['ident']); // circuit 2 switched off: no variable left behind
            }
        }
        $this->RegisterVariableFloat('OilEstimate', 'Oil consumption (estimated, total)', 'OilBurner.Liters', 120);
        $this->RegisterVariableFloat('OilToday', 'Oil consumption today (estimated)', 'OilBurner.Liters', 121);
        $this->RegisterVariableFloat('OilWeek', 'Oil consumption this week (estimated)', 'OilBurner.Liters', 122);
        $this->RegisterVariableFloat('OilMonth', 'Oil consumption this month (estimated)', 'OilBurner.Liters', 123);
        $this->RegisterVariableString('ErrorHistory', 'Error history (JSON)', '', 300);
        $this->RegisterVariableString('LastError', 'Last error', '', 310);
        $this->RegisterVariableString('Schedules', 'Schedules (JSON)', '', 320);
        $this->RegisterVariableString('SchedulesHtml', 'Schedules (table)', '~HTMLBox', 321);
        $this->RegisterVariableString('SchedulesText', 'Schedules (text)', '', 322);
        $this->RegisterVariableInteger('LastRead', 'Last successful read', '~UnixTimestamp', 400);

        if (IPS_GetKernelRunlevel() != KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        if (!$this->IsConfigured()) {
            $this->SetTimerInterval('Poll', 0);
            $this->ChangeStatus(104);
            return;
        }

        $this->WriteAttributeString('PendingTask', '');
        $this->WriteAttributeInteger('LastSlowRun', 0);
        $this->WriteAttributeInteger('LastScheduleRun', 0);
        $this->ConfigureArchive();
        $this->SetTimerInterval('Poll', 1000);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);

        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /**
     * Reads the next group of values. Called by the timer and by the "Read now" button.
     * Fast values every few seconds, slow values (errors, settings) and schedules rarely.
     */
    public function Poll()
    {
        if ($this->GetBuffer('Busy') === '1') {
            $this->SendDebug('Poll', 'Previous run is still active, skipped', 0);
            return;
        }
        $this->SetBuffer('Busy', '1');
        try {
            $this->PollOnce();
        } finally {
            $this->SetBuffer('Busy', '0');
        }
    }

    // ------------------------------------------------------------------ poll

    private function PollOnce(): void
    {
        if (!$this->IsConfigured()) {
            $this->SendDebug('Poll', 'Not configured: host is missing', 0);
            $this->SetTimerInterval('Poll', 0);
            $this->ChangeStatus(104);
            return;
        }

        $started = microtime(true);
        $fastSeconds = max(5, $this->ReadPropertyInteger('FastSeconds'));

        $task = $this->ReadAttributeString('PendingTask');
        if ($task !== self::TASK_SLOW && $task !== self::TASK_SCHEDULES) {
            $task = self::TASK_FAST;
        }
        $this->WriteAttributeString('PendingTask', '');
        if ($task === self::TASK_FAST) {
            $this->SetBuffer('FastStarted', (string) $started);
        }

        $ok = false;
        try {
            $client = $this->CreateClient();
            switch ($task) {
                case self::TASK_SLOW:
                    $this->RunSlow($client);
                    $this->WriteAttributeInteger('LastSlowRun', time());
                    break;
                case self::TASK_SCHEDULES:
                    $this->RunSchedules($client);
                    $this->WriteAttributeInteger('LastScheduleRun', time());
                    break;
                default:
                    $this->RunFast($client);
            }
            $this->ChangeStatus(102);
            $ok = true;
        } catch (OilBurnerConnectionException $e) {
            $this->SendDebug('Poll', 'Connection problem: ' . $e->getMessage(), 0);
            $this->ChangeStatus(201);
        } catch (OilBurnerNoAnswerException $e) {
            $this->SendDebug('Poll', 'Heating does not answer: ' . $e->getMessage(), 0);
            $this->ChangeStatus(202);
        } catch (Throwable $e) {
            $this->SendDebug('Poll', 'Unexpected error: ' . $e->getMessage(), 0);
            $this->ChangeStatus(201);
        }

        // What is due next? A slow group runs in its own call so one call never takes long.
        $next = '';
        if ($ok) {
            $now = time();
            if ($task !== self::TASK_SLOW
                && $now - $this->ReadAttributeInteger('LastSlowRun') >= max(5, $this->ReadPropertyInteger('SlowMinutes')) * 60) {
                $next = self::TASK_SLOW;
            } elseif ($task !== self::TASK_SCHEDULES
                && $now - $this->ReadAttributeInteger('LastScheduleRun') >= max(5, $this->ReadPropertyInteger('ScheduleMinutes')) * 60) {
                $next = self::TASK_SCHEDULES;
            }
        }
        $this->WriteAttributeString('PendingTask', $next);

        if (!$ok) {
            $delay = max($fastSeconds, 60.0);
        } elseif ($next !== '') {
            $delay = 1.0;
        } else {
            $fastStarted = (float) $this->GetBuffer('FastStarted');
            $delay = $fastStarted > 0 ? $fastSeconds - (microtime(true) - $fastStarted) : $fastSeconds;
            $delay = max(1.0, $delay);
        }
        $this->SetTimerInterval('Poll', (int) round($delay * 1000));
        $this->SendDebug('Poll', sprintf('Task "%s" %s in %.1f s, next run in %.1f s%s', $task, $ok ? 'done' : 'failed', microtime(true) - $started, $delay, $next !== '' ? ' (' . $next . ')' : ''), 0);
    }

    private function RunFast(OilBurnerVcontrolClient $client): void
    {
        $definitions = $this->Definitions(self::TASK_FAST);
        $replies = $client->Query($this->Commands($definitions), self::TIME_BUDGET_SECONDS);
        $this->AssertAnswering($replies);

        $changed = $this->ApplyDefinitions($definitions, $replies);
        $this->UpdateEstimate($replies);
        $this->SetValue('LastRead', time());
        $this->SendDebug('Fast', sprintf('%d value(s) changed', $changed), 0);
    }

    private function RunSlow(OilBurnerVcontrolClient $client): void
    {
        $definitions = $this->Definitions(self::TASK_SLOW);
        $commands = $this->Commands($definitions);
        for ($i = 0; $i < self::ERROR_ENTRIES; $i++) {
            $commands[] = 'getError' . $i;
        }
        $replies = $client->Query($commands, self::TIME_BUDGET_SECONDS);
        $this->AssertAnswering($replies);

        $changed = $this->ApplyDefinitions($definitions, $replies);

        $entries = [];
        for ($i = 0; $i < self::ERROR_ENTRIES; $i++) {
            $reply = $replies['getError' . $i] ?? null;
            if ($reply === null || !$reply['ok']) {
                continue;
            }
            $entry = OilBurnerValueParser::ErrorEntry($reply['text']);
            if ($entry !== null) {
                $entries[] = $entry + ['index' => $i];
            }
        }
        if (count($entries) > 0) {
            $json = json_encode($entries, JSON_UNESCAPED_SLASHES);
            if ($this->Publish('ErrorHistory', $json, 0.0)) {
                $changed++;
            }
            $latest = $entries[0];
            $line = trim($latest['time'] . ' ' . $latest['text'] . ($latest['code'] !== '' ? ' (' . $latest['code'] . ')' : ''));
            if ($this->Publish('LastError', $line, 0.0)) {
                $changed++;
            }
        }
        $this->SendDebug('Slow', sprintf('%d value(s) changed, %d error entries read', $changed, count($entries)), 0);
    }

    private function RunSchedules(OilBurnerVcontrolClient $client): void
    {
        $commands = [];
        foreach ($this->ActiveCircuits() as $circuit) {
            foreach (self::DAYS as $day) {
                $commands[] = 'getTimer' . $circuit . $day;
            }
        }
        $replies = $client->Query($commands, self::TIME_BUDGET_SECONDS);
        $this->AssertAnswering($replies);

        $schedules = [];
        foreach ($this->ActiveCircuits() as $name => $circuit) {
            foreach (self::DAYS as $dayName => $day) {
                $reply = $replies['getTimer' . $circuit . $day] ?? null;
                if ($reply === null || !$reply['ok']) {
                    $this->SendDebug('Schedules', 'Incomplete read, keeping the previous schedules', 0);
                    return;
                }
                $schedules[$name][$dayName] = OilBurnerValueParser::Schedule($reply['text']);
            }
        }
        $changed = $this->Publish('Schedules', json_encode($schedules, JSON_UNESCAPED_SLASHES), 0.0);
        $this->Publish('SchedulesHtml', OilBurnerScheduleFormatter::Html($schedules), 0.0);
        $this->Publish('SchedulesText', OilBurnerScheduleFormatter::Text($schedules), 0.0);
        $this->SendDebug('Schedules', $changed ? 'Schedules changed' : 'Schedules unchanged', 0);
    }

    /** The first command failing means the controller is not answering at all. */
    private function AssertAnswering(array $replies): void
    {
        foreach ($replies as $reply) {
            if (!$reply['ok'] && !$reply['skipped']) {
                throw new OilBurnerNoAnswerException($reply['text']);
            }
            return;
        }
    }

    private function UpdateEstimate(array $replies): void
    {
        $hours1 = $this->NumberOf($replies, 'getBrennerStunden1');
        $hours2 = $this->NumberOf($replies, 'getBrennerStunden2');
        if ($hours1 === null || $hours2 === null) {
            $this->SendDebug('Oil', 'Burner hours not available in this run, estimate unchanged', 0);
            return;
        }

        $stored = json_decode($this->ReadAttributeString('EstimatorState'), true);
        $step = OilBurnerEstimator::Step(
            is_array($stored) ? $stored : null,
            $hours1,
            $hours2,
            time(),
            $this->ReadPropertyFloat('FlowStage1'),
            $this->ReadPropertyFloat('FlowStage2'),
            $this->ReadPropertyBoolean('Stage2InStage1')
        );
        $this->WriteAttributeString('EstimatorState', json_encode($step['state']));

        if ($step['note'] !== 'ok' && $step['note'] !== 'baseline') {
            $this->SendDebug('Oil', 'Baseline restarted: ' . $step['note'], 0);
        }
        if ($this->ReadPropertyFloat('FlowStage1') <= 0.0 && $this->ReadPropertyFloat('FlowStage2') <= 0.0) {
            return; // no flow configured yet, the baseline above is still kept up to date
        }

        $total = $this->ReadAttributeFloat('OilAccumulated') + $step['litres'];
        $this->WriteAttributeFloat('OilAccumulated', $total);
        $this->Publish('OilEstimate', round($total, 3), max(0.0, $this->ReadPropertyFloat('OilDeadband')));
        $this->UpdatePeriods($total, time());
    }

    /**
     * Consumption since the start of the day, the week (Monday) and the month, taken from the
     * running total. A period starts again with 0 when its date changes. The very first time the
     * start values are read from the archive, so the values are right from the beginning.
     */
    private function UpdatePeriods(float $total, int $now): void
    {
        $keys = ['day' => date('Y-m-d', $now), 'week' => date('o-\WW', $now), 'month' => date('Y-m', $now)];
        $starts = [
            'day' => (int) strtotime('today 00:00', $now),
            'week' => (int) strtotime('monday this week 00:00', $now),
            'month' => (int) strtotime('first day of this month 00:00', $now),
        ];
        $idents = ['day' => 'OilToday', 'week' => 'OilWeek', 'month' => 'OilMonth'];

        $state = json_decode($this->ReadAttributeString('OilPeriods'), true);
        if (!is_array($state)) {
            $state = [];
        }
        $deadband = max(0.0, $this->ReadPropertyFloat('OilDeadband'));
        foreach ($idents as $period => $ident) {
            $forced = false;
            if (!isset($state[$period]['key']) || $state[$period]['key'] !== $keys[$period]) {
                $first = !isset($state[$period]['key']);
                $state[$period] = ['key' => $keys[$period], 'base' => $first ? $this->ArchivedTotalBefore($starts[$period], $total) : $total];
                $forced = true;
            }
            $litres = round(max(0.0, $total - (float) $state[$period]['base']), 3);
            if ($forced) {
                $this->SetValue($ident, $litres);
            } else {
                $this->Publish($ident, $litres, $deadband);
            }
        }
        $this->WriteAttributeString('OilPeriods', json_encode($state));
    }

    /**
     * The estimate as the archive knew it just before $timestamp. Without logging there is no
     * history, so the period starts now ($fallback). With logging but no older value the estimate
     * had not started yet, so it was 0.
     */
    private function ArchivedTotalBefore(int $timestamp, float $fallback): float
    {
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE_ID);
        if (count($archives) === 0) {
            return $fallback;
        }
        $id = $this->GetIDForIdent('OilEstimate');
        if (!AC_GetLoggingStatus($archives[0], $id)) {
            return $fallback;
        }
        $values = AC_GetLoggedValues($archives[0], $id, 0, $timestamp - 1, 1);
        if (!is_array($values) || count($values) === 0) {
            return 0.0;
        }
        return min((float) $values[0]['Value'], $fallback);
    }

    // ------------------------------------------------------------ publishing

    private function ApplyDefinitions(array $definitions, array $replies): int
    {
        $changed = 0;
        foreach ($definitions as $d) {
            $reply = $replies[$d['cmd']] ?? null;
            if ($reply === null || !$reply['ok']) {
                $this->SendDebug('Value', $d['ident'] . ': no value (' . ($reply['text'] ?? 'not requested') . ')', 0);
                continue;
            }
            $value = $this->Convert($d, $reply['text']);
            if ($value === null) {
                $this->SendDebug('Value', $d['ident'] . ': ignored "' . $reply['text'] . '"', 0);
                continue;
            }
            if ($this->Publish($d['ident'], $value, $this->DeadbandFor($d['db']))) {
                $changed++;
            }
        }
        return $changed;
    }

    /** @return bool|int|float|string|null */
    private function Convert(array $d, string $text)
    {
        if ($d['type'] === 'string') {
            return OilBurnerValueParser::Text($text);
        }
        $number = OilBurnerValueParser::Number($text);
        if ($number === null) {
            return null;
        }
        switch ($d['type']) {
            case 'bool':
                return $number != 0.0;
            case 'int':
                return (int) round($number);
            default:
                if ($d['profile'] === '~Temperature' && abs($number) >= self::SENSOR_INVALID_FROM) {
                    return null; // no sensor connected
                }
                return $number;
        }
    }

    /**
     * Writes the value only when it is new or differs from the last written value by at least
     * the deadband. This keeps the archive small and stops values from flapping.
     */
    private function Publish(string $ident, $value, float $deadband): bool
    {
        $id = $this->GetIDForIdent($ident);
        $variable = IPS_GetVariable($id);
        if ($variable['VariableUpdated'] > 0) {
            $old = $this->GetValue($ident);
            if (is_int($value) || is_float($value)) {
                $difference = abs((float) $value - (float) $old);
                if ($deadband > 0.0 ? ($difference + 1.0E-9 < $deadband) : ($difference < 1.0E-9)) {
                    return false;
                }
            } elseif ($value === $old) {
                return false;
            }
        }
        $this->SetValue($ident, $value);
        return true;
    }

    private function DeadbandFor(string $key): float
    {
        switch ($key) {
            case 'temp':
                return max(0.0, $this->ReadPropertyFloat('TemperatureDeadband'));
            case 'power':
                return max(0.0, $this->ReadPropertyFloat('PowerDeadband'));
            case 'hours':
                return max(0.0, $this->ReadPropertyFloat('HoursDeadband'));
            default:
                return 0.0;
        }
    }

    // ------------------------------------------------------------ definitions

    /**
     * ident, caption, type, profile, vcontrold command, task, deadband, position, archive.
     * Burner values come first so a cut-off by the time budget never loses the oil data.
     * Circuit 2 rows (ident ends with "M2") are only returned when circuit 2 is switched on,
     * unless $all is set; then every row comes back with its "active" flag.
     */
    private function Definitions(string $task = '', bool $all = false): array
    {
        $circuit2 = $this->ReadPropertyBoolean('UseCircuit2');
        $rows = [
            ['BurnerHours1', 'Burner hours stage 1', 'float', 'OilBurner.Hours', 'getBrennerStunden1', self::TASK_FAST, 'hours', 10, self::AGGREGATION_COUNTER],
            ['BurnerHours2', 'Burner hours stage 2', 'float', 'OilBurner.Hours', 'getBrennerStunden2', self::TASK_FAST, 'hours', 20, self::AGGREGATION_COUNTER],
            ['BurnerStarts', 'Burner starts', 'int', 'OilBurner.Count', 'getBrennerStarts', self::TASK_FAST, 'none', 30, self::AGGREGATION_COUNTER],
            ['BurnerPower', 'Burner power', 'float', 'OilBurner.Percent', 'getLeistungIst', self::TASK_FAST, 'power', 40, self::AGGREGATION_STANDARD],
            ['BurnerActive', 'Burner active', 'bool', 'OilBurner.OnOff', 'getBrennerStatus', self::TASK_FAST, 'none', 50, self::AGGREGATION_STANDARD],
            ['OutdoorTemp', 'Outdoor temperature', 'float', '~Temperature', 'getTempA', self::TASK_FAST, 'temp', 200, self::AGGREGATION_STANDARD],
            ['OutdoorTempDamped', 'Outdoor temperature (damped)', 'float', '~Temperature', 'getTempAged', self::TASK_FAST, 'temp', 210, null],
            ['BoilerTemp', 'Boiler temperature', 'float', '~Temperature', 'getTempKist', self::TASK_FAST, 'temp', 220, self::AGGREGATION_STANDARD],
            ['BoilerSetpoint', 'Boiler setpoint', 'float', '~Temperature', 'getTempKsoll', self::TASK_FAST, 'temp', 230, self::AGGREGATION_STANDARD],
            ['ExhaustTemp', 'Exhaust temperature', 'float', '~Temperature', 'getTempAbgas', self::TASK_FAST, 'temp', 240, self::AGGREGATION_STANDARD],
            ['DhwTemp', 'Hot water temperature', 'float', '~Temperature', 'getTempWWist', self::TASK_FAST, 'temp', 250, self::AGGREGATION_STANDARD],
            ['DhwSetpoint', 'Hot water setpoint', 'float', '~Temperature', 'getTempWWsoll', self::TASK_FAST, 'temp', 260, self::AGGREGATION_STANDARD],
            ['FlowTemp', 'Flow temperature circuit 1', 'float', '~Temperature', 'getTempVListM1', self::TASK_FAST, 'temp', 270, self::AGGREGATION_STANDARD],
            ['FlowSetpoint', 'Flow setpoint circuit 1', 'float', '~Temperature', 'getTempVLsollM1', self::TASK_FAST, 'temp', 280, self::AGGREGATION_STANDARD],
            ['ReturnTemp', 'Return temperature', 'float', '~Temperature', 'getTempRL17A', self::TASK_FAST, 'temp', 290, self::AGGREGATION_STANDARD],
            ['HeatingPumpSpeed', 'Heating pump circuit 1', 'float', 'OilBurner.Percent', 'getPumpeStatusM1', self::TASK_FAST, 'power', 60, null],
            ['InternalPump', 'Internal pump', 'bool', 'OilBurner.OnOff', 'getPumpeStatusIntern', self::TASK_FAST, 'none', 70, self::AGGREGATION_STANDARD],
            ['DhwChargePump', 'Hot water charge pump', 'bool', 'OilBurner.OnOff', 'getPumpeStatusSp', self::TASK_FAST, 'none', 80, self::AGGREGATION_STANDARD],
            ['CirculationPump', 'Circulation pump', 'bool', 'OilBurner.OnOff', 'getPumpeStatusZirku', self::TASK_FAST, 'none', 90, self::AGGREGATION_STANDARD],
            ['DiverterValve', 'Diverter valve', 'string', '', 'getUmschaltventil', self::TASK_FAST, 'none', 100, null],
            ['OperatingModeM1', 'Operating mode circuit 1', 'string', '', 'getBetriebArtM1', self::TASK_FAST, 'none', 130, null],
            ['EconomyModeM1', 'Economy mode circuit 1', 'bool', 'OilBurner.OnOff', 'getBetriebSparM1', self::TASK_FAST, 'none', 140, null],
            ['PartyModeM1', 'Party mode circuit 1', 'bool', 'OilBurner.OnOff', 'getBetriebPartyM1', self::TASK_FAST, 'none', 150, self::AGGREGATION_STANDARD],
            ['CollectiveFault', 'Collective fault', 'bool', 'OilBurner.Fault', 'getStatusStoerung', self::TASK_FAST, 'none', 160, self::AGGREGATION_STANDARD],

            ['OperatingModeM2', 'Operating mode circuit 2', 'string', '', 'getBetriebArtM2', self::TASK_SLOW, 'none', 135, null],
            ['EconomyModeM2', 'Economy mode circuit 2', 'bool', 'OilBurner.OnOff', 'getBetriebSparM2', self::TASK_SLOW, 'none', 145, null],
            ['PartyModeM2', 'Party mode circuit 2', 'bool', 'OilBurner.OnOff', 'getBetriebPartyM2', self::TASK_SLOW, 'none', 155, null],
            ['RoomSetpointNormalM1', 'Room setpoint normal circuit 1', 'float', '~Temperature', 'getTempRaumNorSollM1', self::TASK_SLOW, 'none', 500, null],
            ['RoomSetpointReducedM1', 'Room setpoint reduced circuit 1', 'float', '~Temperature', 'getTempRaumRedSollM1', self::TASK_SLOW, 'none', 510, null],
            ['PartySetpointM1', 'Party setpoint circuit 1', 'float', '~Temperature', 'getTempPartyM1', self::TASK_SLOW, 'none', 520, null],
            ['CurveSlopeM1', 'Heating curve slope circuit 1', 'float', 'OilBurner.Curve', 'getNeigungM1', self::TASK_SLOW, 'none', 530, null],
            ['CurveLevelM1', 'Heating curve level circuit 1', 'float', 'OilBurner.Curve', 'getNiveauM1', self::TASK_SLOW, 'none', 540, null],
            ['RoomSetpointNormalM2', 'Room setpoint normal circuit 2', 'float', '~Temperature', 'getTempRaumNorSollM2', self::TASK_SLOW, 'none', 600, null],
            ['RoomSetpointReducedM2', 'Room setpoint reduced circuit 2', 'float', '~Temperature', 'getTempRaumRedSollM2', self::TASK_SLOW, 'none', 610, null],
            ['PartySetpointM2', 'Party setpoint circuit 2', 'float', '~Temperature', 'getTempPartyM2', self::TASK_SLOW, 'none', 620, null],
            ['CurveSlopeM2', 'Heating curve slope circuit 2', 'float', 'OilBurner.Curve', 'getNeigungM2', self::TASK_SLOW, 'none', 630, null],
            ['CurveLevelM2', 'Heating curve level circuit 2', 'float', 'OilBurner.Curve', 'getNiveauM2', self::TASK_SLOW, 'none', 640, null],
        ];

        $result = [];
        foreach ($rows as $row) {
            if ($task !== '' && $row[5] !== $task) {
                continue;
            }
            $active = $circuit2 || substr($row[0], -2) !== 'M2';
            if (!$active && !$all) {
                continue;
            }
            $result[] = [
                'ident' => $row[0], 'caption' => $row[1], 'type' => $row[2], 'profile' => $row[3],
                'cmd' => $row[4], 'task' => $row[5], 'db' => $row[6], 'pos' => $row[7], 'archive' => $row[8],
                'active' => $active,
            ];
        }
        return $result;
    }

    /** Circuits to read the schedules of; heating circuit 2 only when it is switched on. */
    private function ActiveCircuits(): array
    {
        $circuits = self::CIRCUITS;
        if (!$this->ReadPropertyBoolean('UseCircuit2')) {
            unset($circuits['heating2']);
        }
        return $circuits;
    }

    /** @return string[] */
    private function Commands(array $definitions): array
    {
        $commands = [];
        foreach ($definitions as $d) {
            $commands[$d['cmd']] = $d['cmd'];
        }
        return array_values($commands);
    }

    private function NumberOf(array $replies, string $command): ?float
    {
        $reply = $replies[$command] ?? null;
        if ($reply === null || !$reply['ok']) {
            return null;
        }
        return OilBurnerValueParser::Number($reply['text']);
    }

    // ----------------------------------------------------------------- setup

    protected function CreateClient(): OilBurnerVcontrolClient
    {
        return new OilBurnerVcontrolClient(
            trim($this->ReadPropertyString('Host')),
            $this->ReadPropertyInteger('Port')
        );
    }

    private function IsConfigured(): bool
    {
        return trim($this->ReadPropertyString('Host')) !== '' && $this->ReadPropertyInteger('Port') > 0;
    }

    private function ChangeStatus(int $status): void
    {
        if ($this->GetStatus() === $status) {
            return;
        }
        $this->SetStatus($status);
        $texts = [
            102 => 'Connected, values are being read',
            104 => 'Not configured',
            201 => 'vcontrold is not reachable',
            202 => 'vcontrold is reachable, but the heating does not answer',
        ];
        $this->LogMessage('Oil Burner: ' . ($texts[$status] ?? (string) $status), KL_MESSAGE);
    }

    private function RegisterTyped(string $ident, string $caption, string $type, string $profile, int $position): void
    {
        switch ($type) {
            case 'bool':
                $this->RegisterVariableBoolean($ident, $caption, $profile, $position);
                break;
            case 'int':
                $this->RegisterVariableInteger($ident, $caption, $profile, $position);
                break;
            case 'string':
                $this->RegisterVariableString($ident, $caption, $profile, $position);
                break;
            default:
                $this->RegisterVariableFloat($ident, $caption, $profile, $position);
        }
    }

    private function EnsureProfile(string $name, int $type, string $suffix, int $digits, float $min, float $max, array $associations = []): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, '', $suffix);
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        if ($type !== VARIABLETYPE_BOOLEAN) {
            IPS_SetVariableProfileValues($name, $min, $max, 0);
        }
        foreach ($associations as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], $a[3]);
        }
    }

    /**
     * Switches on logging for the numeric values. Counters get the counter aggregation.
     * Skipped when "Set up archive" is off.
     */
    private function ConfigureArchive(): void
    {
        if (!$this->ReadPropertyBoolean('ConfigureArchive')) {
            return;
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE_ID);
        if (count($archives) === 0) {
            return;
        }
        $archive = $archives[0];

        $wanted = ['OilEstimate' => self::AGGREGATION_COUNTER];
        foreach ($this->Definitions() as $d) {
            if ($d['archive'] !== null) {
                $wanted[$d['ident']] = $d['archive'];
            }
        }

        $changed = false;
        foreach ($wanted as $ident => $aggregation) {
            $id = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($archive, $id)) {
                AC_SetLoggingStatus($archive, $id, true);
                $changed = true;
            }
            if (AC_GetAggregationType($archive, $id) !== $aggregation) {
                AC_SetAggregationType($archive, $id, $aggregation);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archive);
        }
    }
}
