# Outbound packet measurements for 5.53.2-erodia.11

Compare the .10 tag (f40ab89) and .11 using the same script from .11. Run from the repository root with dependencies installed in both checkouts.

```sh
php tools/performance/packets.php /path/to/erodia.10
php tools/performance/packets.php /path/to/erodia.11
```

Local Windows run on an i7-13700K, process affinity set to logical CPU 6, bundled PHP 8.5.14, libdeflate and packetbatch 0.3.2 loaded. The grouped native session flush is a separate path and was not timed here. Run order was A B B A twice in separate processes. Each result is the median of four process medians, each based on seven timed loops after warmup. Peak is incremental PHP memory during a separate call, excluding input and the retained reference result. Native allocations and total RSS are not captured. All 14 output SHA-256 digests matched across both revisions. See [process medians and hashes](packets-11.csv).

| Case | .10 us | .11 us | Time change | .10 peak bytes | .11 peak bytes |
|---|---:|---:|---:|---:|---:|
| flat.snapshot | 11.112 | 8.706 | -21.6% | 2392 | 2392 |
| flat.payload | 9.960 | 8.035 | -19.3% | 1192 | 808 |
| flat.batch | 31.674 | 26.652 | -15.9% | 4400 | 4232 |
| flat.cached | 33.338 | 28.360 | -14.9% | 4984 | 4888 |
| dense.snapshot | 19.533 | 19.383 | -0.8% | 173464 | 173464 |
| dense.payload | 41.788 | 37.591 | -10.0% | 138128 | 138128 |
| dense.batch | 564.070 | 561.594 | -0.4% | 468552 | 395832 |
| dense.cached | 84.181 | 80.565 | -4.3% | 282600 | 282504 |
| frame.1.512 | 0.170 | 0.098 | -42.2% | 1376 | 640 |
| frame.1.32768 | 1.222 | 0.623 | -49.0% | 73824 | 36864 |
| frame.1.262144 | 8.305 | 4.207 | -49.3% | 532576 | 266240 |
| frame.1.1048576 | 491.169 | 18.332 | -96.3% | 2105440 | 1052672 |
| frame.4.32768 | 4.569 | 2.332 | -49.0% | 270432 | 135512 |
| frame.16.65536 | 39.157 | 18.005 | -54.0% | 2105440 | 1053880 |

* Flat uses five uniform stone sections. Dense fills all 24 sections with seeded random choices of eight blocks and four biomes. Snapshot measures the main-thread terrain serializer. Payload converts an existing snapshot into Bedrock chunk data.
* Batch includes snapshot, task construction, inline worker execution, level 6 compression and completion. Cached uses the client blob cache representation, including hashes and local blob storage. Neither case includes scheduling delay, client transport or gameplay.
* Frame.N.L measures the Bedrock length prefixes and assembly of N already encoded buffers of L bytes each. A pack fragment contains up to 262144 data bytes plus packet fields. The 1 MiB single-buffer result is particularly sensitive to Windows allocator behaviour. Compression and socket writes are excluded from these rows.
* The dense uncached task remains dominated by compression. Treat the 0.4% difference as noise. Its PHP peak dropped by 72720 bytes. These timings do not imply a corresponding TPS gain. The network format, compression settings, plugin events and per-session receipt handling are unchanged.
