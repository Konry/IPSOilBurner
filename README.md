# Oil Burner (IP-Symcon module)

Reads a Viessmann oil boiler through [vcontrold](https://github.com/openv/vcontrold) (Optolink adapter) and shows the values in IP-Symcon: temperatures, burner power, burner hours and starts, pumps, operating modes, error history, schedules, and an estimate of the oil consumption.

**Read only.** The module sends nothing but `get` commands. This is enforced in the code (`libs/VcontrolClient.php` rejects every other command before it reaches the socket), the instance has no action handler, and none of its variables can be switched.

## Requirements

- A Viessmann controller with an Optolink interface and an Optolink USB adapter.
- vcontrold (0.98.x) running on a host that has the adapter, with a device definition that fits your controller.
- IP-Symcon 6.0 or newer, able to reach the vcontrold TCP port.

vcontrold has no login. Allow the port only for the Symcon host (firewall of the vcontrold host). Anyone who can reach the port can also change the heating through vcontrold, for example with its `raw` command or any `set...` command. The folder [`pi/vcontrold-guard`](pi/vcontrold-guard/README.md) has a small guard for the Pi that lets only `get` commands through and removes the set commands from vcontrold. Using it is recommended.

## Setup

1. In Module Control add `https://github.com/Konry/IPSOilBurner`.
2. Create an instance of **Oil Burner**.
3. Enter host and port of vcontrold (default port 3002).
4. For the oil estimate enter the fuel flow of your burner (see below).
5. Tick **Second heating circuit is installed** only if you have one. By default circuit 2 is off: it is not read, its variables do not exist and it does not appear in the schedules. Switching it off later removes its variables again.

## Variables

| Group | Variables |
|---|---|
| Burner | burner hours stage 1 and 2, burner starts, burner power (%), burner active |
| Temperatures | outdoor (and damped), boiler (actual, setpoint), exhaust, hot water (actual, setpoint), flow circuit 1 (actual, setpoint), return |
| Pumps | heating pump circuit 1 (%), internal pump, hot water charge pump, circulation pump, diverter valve |
| Modes | operating mode, economy mode, party mode (circuit 1; circuit 2 in the slow group, only if switched on), collective fault |
| Settings (read) | room setpoint normal and reduced, party setpoint, heating curve slope and level (circuit 2 only if switched on) |
| Text | `ErrorHistory` (JSON), `LastError`, `Schedules` (JSON), `Schedules (table)` (HTML box, one row per day), `Schedules (text)` (plain text) |
| Estimate | `OilEstimate` (litres, counter), `OilToday`, `OilWeek`, `OilMonth` (litres since the start of the day, the week or the month) |
| Info | `LastRead` (time of the last successful read) |

`ErrorHistory` is a JSON list, newest first:

```json
[{"time": "2026-06-02T13:56:32+0100", "code": "0F", "text": "...", "index": 0}]
```

`Schedules` is a JSON object with the circuits `heating1`, `heating2` (only if circuit 2 is switched on), `dhw`, `circulation`, each with the days `Mon` to `Sun` and a list of switching times:

```json
{"circulation": {"Mon": [{"on": "06:50", "off": "08:00"}, {"on": "17:30", "off": "22:00"}]}}
```

The times are shown the way vcontrold decodes them. Compare them with the display of your controller once.

## Reading and writing values

| What | Default interval |
|---|---|
| Temperatures, burner, pumps, modes | 15 s (about 5 s per round on the Optolink link) |
| Error history and settings | 30 min |
| Schedules | 60 min |

The slow groups run in a call of their own, so one call never takes long.

A value is written to its variable only when it is new or differs from the last written value by at least the configured minimum change (defaults: temperatures 0.3 K, burner power 1 %, hours 0.02 h, oil 0.1 l). Counters and states are written when they change. This keeps the archive small and stops values from flapping. With **Set up the archive** switched on, the module turns on logging for the numeric variables (counter aggregation for hours, starts and the oil estimate); the JSON texts are never logged.

## Oil estimate

The controller has no usable oil counter, so the module computes it from the burner hour counters:

```
litres = hours in stage 1 only * flow stage 1 + hours in stage 2 * flow stage 2
```

Enter the fuel flow in l/h for each stage. A first value is nozzle size or burner output divided by about 10 kWh per litre. If the stage 1 counter of your controller keeps running while stage 2 is on, switch on **Stage 1 hours also count while stage 2 runs**. Compare the estimate with a real tank level for a few weeks and correct the flows.

`OilEstimate` only ever counts up and is logged with counter aggregation, so an archive chart can show it per hour, day, week, month or year. `OilToday`, `OilWeek` (from Monday) and `OilMonth` start again with 0 when the period changes and are not logged. The first time, their start values are taken from the archive history of `OilEstimate`, so they are right at once (without archive logging they start counting from the first read). All of them are estimates until the flows are checked against a real tank level.

The estimate starts at 0 when the module first reads the counters. A counter that goes backwards, or grows faster than time allows, restarts the baseline and adds nothing.

## Planned: writing (not implemented)

Writing to the heating is not part of this module yet. If it is added, these rules are fixed in advance and will be enforced in the code that builds the command, not only in the form:

- A room temperature setpoint (normal, reduced, party) is accepted only from **15 to 25 degrees C**, both limits included. Anything outside is rejected with an error and no command is sent. Values are never silently clamped to the limit.
- Hot water setpoint stays read-only.
- Every write needs an explicit opt-in on the instance, is logged, and is covered by tests against a fake vcontrold before it is released.

## Status

| Code | Meaning |
|---|---|
| 102 | Connected, values are being read |
| 104 | Not configured |
| 201 | vcontrold is not reachable |
| 202 | vcontrold is reachable, but the heating does not answer (Optolink head not attached or controller off) |

## License

MIT, see `LICENSE`.
