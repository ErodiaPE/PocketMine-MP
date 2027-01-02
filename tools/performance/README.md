# Local Bedrock load tests

Use disposable flat worlds with offline authentication on loopback only. The client always targets the NetherNet HTTP endpoint at `127.0.0.1:29641`. It uses synthetic offline identities, moves players, damages them and removes blocks. Never point a production world at this harness. Reset the world **and player saves** between trials.

## Reproduce

1. Build the client here with `go build -o load.exe .` using Go 1.26 or newer. Install Python 3 and psutil for process measurements. The client can also run independently.
2. On PocketMine use `server-ip=127.0.0.1`, `server-port=29641`, `enable-ipv6=off`, `xbox-auth=off`, `view-distance=4`, `max-players=100`, `level-type=FLAT`, `level-seed=42` and `spawn-protection=0`. Use a fresh data directory and run once to generate the world. Install DevTools and copy the BenchProbe directory into plugins. Put the measurement plugin only on test servers. It retains samples until shutdown.
3. Start the server, wait for startup, then run one command below. Replace 1234 with the server process ID. Stop PocketMine normally to obtain `plugin_data/BenchProbe/samples.json`.
4. For Dragonfly use the same local endpoint, authentication off, maximum chunk radius 4 and a fresh flat world. Set `srv.World().SetDefaultGameMode(world.GameModeSurvival)` before Listen. Pass `-feet-y -60` for its four-layer generator. For PowerNukkitX use a fresh flat world, survival, radius 4, spawn threshold 16, spawn protection and radius 0, and `-feet-y 5`. Verify terrain height when changing versions.

```sh
python measure.py 1234 ./load.exe -n 8 -seconds 15 -spacing 1s -feet-y 4
python measure.py 1234 ./load.exe -n 8 -seconds 15 -spacing 1s -feet-y 4 -movement-only
python measure.py 1234 ./load.exe -n 32 -seconds 20 -spacing 150ms -feet-y 4
```

All players must spawn before the two-second warm-up. READY starts the measured window. The client sends an input every 50 ms, oscillating on X over 0.2 blocks. In mixed mode each bot targets the nearest visible player within three blocks once per second and attempts to mine a rotating 5x5 patch by hand. Bots share targets. Once mined, blocks stay absent. The driver allows one second for responses before DONE. End-of-run counters include login traffic and late packets. Discard failed or disconnected runs. Client damage events only count the observing victim. Destruction particles near pending actions can be shared by multiple players. The authoritative counts for PocketMine come from the plugin.

Probe rows contain monotonic nanoseconds, previous tick usage in percent, cumulative move, break and PvP damage events, and online player count. Tick usage saturates at 100%, so report wall intervals separately. Measure CPU time of the server process, including its threads, independently of bot CPU. RSS is sampled every 200 ms. Timing, packet counts, generated terrain, Java warm-up, mob simulation and the work done on each accepted action can vary. Repeat and alternate runs on an idle machine before capacity planning.

## Isolated PHP measurements

Run `php micro.php /path/to/checkout` with Composer dependencies installed for that checkout. Each line gives the method, total hits and seven sorted durations in milliseconds for 10,000 calls after one warm-up. The fixture contains 256 items on a 16x16 stone floor. The unchanged collision-box query is a control. Compare the same PHP binary and INI across revisions. Synthetic query times do not predict whole-server TPS.
