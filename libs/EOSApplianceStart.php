<?php

declare(strict_types=1);

/*
 * Start logic of the EOS Appliance: the desired state per instruction, the start lock
 * (StartPulseTs for the run duration, StartConfirmedTs), manual "run" on the edge and
 * the start bookkeeping after a dispatch. Uses the constants and helpers of EOSAppliance.
 */
if (!trait_exists('EOSApplianceStart')) {
    trait EOSApplianceStart
    {
        protected function desiredFromInstruction(array $instruction): ?array
        {
            $modeId = strtoupper((string) ($instruction['operation_mode_id'] ?? ''));
            if (!in_array($modeId, self::KNOWN_MODES, true)) {
                return null;
            }
            $id = (string) ($instruction['id'] ?? ($instruction['execution_time'] ?? ''));
            $executionTime = (string) ($instruction['execution_time'] ?? '');
            if (!in_array($modeId, self::RUN_MODES, true)) {
                return $this->desiredAppliance(false, false, $id, $executionTime, '');
            }
            $ts = (int) ($instruction['ts'] ?? 0);
            $now = $this->eosNow();
            $this->migrateStartedIds($id, $ts);
            if ($now >= $ts + $this->ReadPropertyInteger('StartGraceMinutes') * 60) {
                // The grace period only limits late starts: a started or running appliance keeps its release.
                if ($this->startLocked($now) || $this->startedFor($ts) || $this->isRunning()) {
                    return $this->desiredAppliance(true, false, $id, $executionTime, $this->Translate('already started'));
                }
                // e.g. Symcon restarted hours after the planned start: do not start late.
                $key = $executionTime . '|' . $modeId;
                if ($this->ReadAttributeString('MissedStartWarned') !== $key) {
                    $this->LogMessage(sprintf($this->Translate('Planned start of %s at %s missed (grace period over), not starting'), $this->ReadPropertyString('DeviceID'), date('H:i', $ts)), KL_WARNING);
                    $this->WriteAttributeString('MissedStartWarned', $key);
                }
                return $this->desiredAppliance(false, false, $id, $executionTime, $this->Translate('start missed (grace period)'), 'RUN');
            }
            $this->releaseUnconfirmedLockout($now, $executionTime);
            $degraded = '';
            $start = false;
            if ($this->startLocked($now) || $this->startedFor($ts)) {
                $degraded = $this->Translate('already started');
            } elseif ($this->isRunning()) {
                $degraded = $this->Translate('already running');
            } else {
                $start = true;
            }
            return $this->desiredAppliance(true, $start, $id, $executionTime, $degraded);
        }

        /** Manual "run" starts once, on the edge into "run" (ManualStartArmed), never again after a reset. */
        protected function desiredManual(int $manualMode): array
        {
            $run = $manualMode === self::MODE_RUN;
            $armed = $run && $this->ReadAttributeBoolean('ManualStartArmed');
            if ($armed && $this->isRunning()) {
                // Already running at the edge: nothing to start, and the edge is used up.
                $this->WriteAttributeBoolean('ManualStartArmed', false);
                $armed = false;
            }
            return $this->desiredAppliance($run, $armed, 'manual', '', '');
        }

        /** Armed only on the edge into "run"; choosing "run" again while in "run" is no new start. */
        protected function onManualModeChanged(int $mode, int $previous): void
        {
            if ($mode !== self::MODE_RUN) {
                $this->WriteAttributeBoolean('ManualStartArmed', false);
            } elseif ($previous !== self::MODE_RUN) {
                $this->WriteAttributeBoolean('ManualStartArmed', true);
            }
        }

        /** RUN row action only for a real start; OFF row action only when stopping is allowed (or manual). */
        protected function rowActionAllowed(array $desired, string $modeRaw): bool
        {
            if ($modeRaw === 'RUN') {
                return !empty($desired['start']);
            }
            return $this->ReadPropertyBoolean('AllowStop') || ($desired['source'] ?? '') === 'manual';
        }

        /**
         * Start bookkeeping. The pulse binding (RUN action, else Enable false->true, else the
         * action/script on change) decides whether a start happened: StartPulseTs then locks
         * further plan starts for the run duration. StartConfirmedTs follows once the enable
         * target (if bound) holds true as well.
         */
        protected function onDispatched(array $desired, array $outcome): void
        {
            $now = $this->eosNow();
            if (!empty($desired['start'])) {
                $pulsed = match ($this->startBinding()) {
                    'row'    => $outcome['row'] === 'fired',
                    'enable' => ($outcome['targets']['Enable'] ?? null) === 'ok',
                    default  => $outcome['chg'] === 'ok',
                };
                if ($pulsed) {
                    $this->WriteAttributeInteger('StartPulseTs', $now);
                    $this->WriteAttributeInteger('StartConfirmedTs', 0);
                    $this->WriteAttributeBoolean('ManualStartArmed', false);
                    // The start is done: a heartbeat or retry of the stored state must not send it again.
                    $stored = $this->eosJsonDecode($this->ReadAttributeString('Desired'), []);
                    if (is_array($stored) && !empty($stored['start'])) {
                        $stored['start'] = false;
                        $stored['context']['Start'] = false;
                        $this->WriteAttributeString('Desired', json_encode($stored, JSON_UNESCAPED_UNICODE));
                    }
                }
            }
            // Confirmed once the enable target (if bound) holds "run" after the pulse, also on a later retry.
            $pulse = $this->ReadAttributeInteger('StartPulseTs');
            $enable = $outcome['targets']['Enable'] ?? null;
            if ($pulse > 0 && ($desired['mode'] ?? null) === self::MODE_RUN && $this->ReadAttributeInteger('StartConfirmedTs') < $pulse
                && ($enable === null || $enable === 'ok' || $enable === 'same')) {
                $this->WriteAttributeInteger('StartConfirmedTs', $now);
            }
        }

        private function desiredAppliance(bool $run, bool $start, string $id, string $executionTime, string $degraded, string $modeRaw = ''): array
        {
            $targets = [];
            if ($run) {
                $targets['Enable'] = true;
            } elseif ($this->ReadPropertyBoolean('AllowStop')) {
                $targets['Enable'] = false;
            }
            $modeRaw = $modeRaw !== '' ? $modeRaw : ($run ? 'RUN' : 'OFF');
            return [
                'modeRaw'       => $modeRaw,
                // One RUN action per planned start: a re-plan of the same start keeps the key,
                // a new cycle (another start time) fires again even without OFF in between.
                'rowKey'        => ($modeRaw === 'RUN' && $executionTime !== '') ? 'RUN@' . $executionTime : $modeRaw,
                'mode'          => $run ? self::MODE_RUN : self::MODE_OFF,
                'factor'        => 0.0,
                'executionTime' => $executionTime,
                'degraded'      => $degraded,
                'targets'       => $targets,
                'context'       => ['Run' => $run, 'Start' => $start, 'InstructionId' => $id],
                'start'         => $start,
                'startId'       => $id,
            ];
        }

        /** Before build 3 starts were remembered by instruction id: an id found there still locks. */
        private function migrateStartedIds(string $id, int $ts): void
        {
            $ids = $this->eosJsonDecode($this->ReadAttributeString('StartedInstructionIds'), []);
            if (!is_array($ids) || $ids === []) {
                return;
            }
            if (in_array($id, $ids, true) && $this->ReadAttributeInteger('StartPulseTs') === 0) {
                $this->WriteAttributeInteger('StartPulseTs', $ts);
                $this->WriteAttributeInteger('StartConfirmedTs', $ts);
            }
            $this->WriteAttributeString('StartedInstructionIds', '[]');
        }

        /**
         * With a running-source variable a start must show up as "running" within 5 minutes;
         * otherwise the pulse did not start anything (e.g. an action that reported OK but failed
         * inside the device) and the lockout is released so the grace period can retry.
         */
        private function releaseUnconfirmedLockout(int $now, string $startKey): void
        {
            $pulse = $this->ReadAttributeInteger('StartPulseTs');
            if ($pulse <= 0 || $this->ReadPropertyInteger('RunningSourceVariable') <= 0 || $now - $pulse < 300 || $this->isRunning()) {
                return;
            }
            if ($this->wasRunningSince($pulse)) {
                return; // it ran (and finished): the lockout stays
            }
            // One retry per planned start; a device that ignores two starts is left to the user.
            $retried = $this->ReadAttributeString('StartRetriedFor');
            if ($retried === $startKey || $retried === $startKey . '|given up') {
                if ($retried === $startKey) {
                    $this->WriteAttributeString('StartRetriedFor', $startKey . '|given up');
                    $this->LogMessage(sprintf($this->Translate('%s did not report running after the retried start either; not starting again'), $this->ReadPropertyString('DeviceID')), KL_WARNING);
                }
                return;
            }
            $binding = $this->startBinding();
            if ($binding === 'enable') {
                // The release target already holds "on": writing "on" again is no new start. Keep the lock, tell the user.
                $this->WriteAttributeString('StartRetriedFor', $startKey . '|given up');
                $this->LogMessage(sprintf($this->Translate('%s did not report running after the start; the start cannot be repeated through the release target, check the device'), $this->ReadPropertyString('DeviceID')), KL_WARNING);
                return;
            }
            $this->WriteAttributeString('StartRetriedFor', $startKey);
            $this->WriteAttributeInteger('StartPulseTs', 0);
            // Let the binding that carries the pulse fire again, not only after an Apply.
            $last = $this->lastSent();
            if ($binding === 'row' && str_starts_with((string) ($last['row']['modeRaw'] ?? ''), 'RUN')) {
                $last['row']['modeRaw'] = null;
            } elseif ($binding === 'chg' && is_array($last['chg'] ?? null)) {
                $last['chg']['state'] = null; // the action/script runs again with Start=true
            }
            $this->WriteAttributeString('LastSent', json_encode($last));
            $this->LogMessage(sprintf($this->Translate('%s did not report running after the start; the start may be retried'), $this->ReadPropertyString('DeviceID')), KL_WARNING);
        }

        /** Which binding carries the start pulse: the RUN action, else the release target, else the action/script on change. */
        private function startBinding(): string
        {
            if ($this->modeMapRow('RUN')['action'] !== '') {
                return 'row';
            }
            return $this->ReadPropertyInteger('TargetEnableVariable') > 0 ? 'enable' : 'chg';
        }

        /** A start pulse within the run duration locks further plan starts. */
        private function startLocked(int $now): bool
        {
            $pulse = $this->ReadAttributeInteger('StartPulseTs');
            return $pulse > 0 && $now < $pulse + max(1, $this->ReadPropertyInteger('DurationH')) * 3600;
        }

        /**
         * A pulse at or after the planned start means this run was started, also once the run
         * duration is over (a save or restart inside a long grace period must not start it again).
         * A retry clears the pulse (releaseUnconfirmedLockout); a new cycle has a later start.
         */
        private function startedFor(int $ts): bool
        {
            return $ts > 0 && $this->ReadAttributeInteger('StartPulseTs') >= $ts;
        }

        /** Did the running-source variable change after $since (the appliance ran and finished)? */
        private function wasRunningSince(int $since): bool
        {
            $var = $this->ReadPropertyInteger('RunningSourceVariable');
            return $var > 0 && IPS_VariableExists($var) && (int) (IPS_GetVariable($var)['VariableChanged'] ?? 0) > $since;
        }

        private function isRunning(): bool
        {
            $var = $this->ReadPropertyInteger('RunningSourceVariable');
            return $var > 0 && IPS_VariableExists($var) && (bool) GetValue($var);
        }
    }
}
