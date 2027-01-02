# Optional chunkcodec extension

The C function converts a FastChunkSerializer snapshot into Bedrock subchunk blobs and biomes inside the existing PocketMine worker. It reads the active translator and biome maps for each call. There are no global caches or callbacks into plugins. New block IDs, unusual layouts and unsupported inputs return null and use the PHP implementation. PHP retains task scheduling, serialization on the main thread, client-cache hashes, tiles, protocol encoding, the selected compressor and completion callbacks. Keep the v1 entry point in sync with the snapshot layout and Bedrock subchunk version 8. Use a new function name for incompatible changes.

## Install and test

The .12 Windows x64 and Linux x86_64 bundles enable the module in their php.ini. A standalone PHAR also works without the module. Match PHP ABI, architecture, debug and thread-safety flags before enabling a custom binary. Check with the actual server executable using php --ri chunkcodec. Remove its extension directive and restart to revert to PHP.

* Linux with matching PHP development tools, from this directory run `phpize && ./configure --enable-chunkcodec && make -j2`. Load the resulting modules/chunkcodec.so with an absolute extension path.
* Windows from an x64 Developer Command Prompt with clang-cl and lld-link on PATH, run `build.cmd C:\sdk\php-8.5.14-devel-vs17-x64`. Load php_chunkcodec.dll. config.w32 is also provided for in-tree builds.
* From the repository root with Composer dependencies, run `php -d extension=/absolute/path/to/chunkcodec.so vendor/bin/phpunit --bootstrap vendor/autoload.php native/chunkcodec/NativeChunkCodecTest.php tests/phpunit/network/mcpe/serializer/ChunkSerializerTest.php`. The direct tests require the module. The regular PHPUnit suite also runs without it.

## Windows measurements

Run `php tools/performance/packets.php . --pool` with the extension off and on. Omit --pool for isolated stages. See [process medians and SHA-256 digests](measurements.csv). The same checkout and PHP 8.5.14 TS runtime were used in both arms. CPU affinity on the i7-13700K was 4 and 6 for the pool and 6 for inline measurements. Order was ABBA four times for the pool and twice for inline. Each process used seven timed rounds after warmup. All output hashes matched.

One real AsyncPool worker, microseconds per completed chunk in a burst, including snapshot, dispatch, result transfer and collection. This measures throughput cost, not per-player latency or TPS. Each burst contains 1024 uniform chunks or 128 mixed or dense chunks. The client-cache case includes hashing and returning blobs to the main thread, excluding later client cache misses.

| Case | PHP us | Module loaded us | Change |
|---|---:|---:|---:|
| flat.batch | 20.069 | 20.363 | +1.5% |
| flat.cached | 19.684 | 19.658 | -0.1% |
| mixed.batch | 102.126 | 99.151 | -2.9% |
| mixed.cached | 30.254 | 22.560 | -25.4% |
| dense.batch | 564.241 | 551.836 | -2.2% |
| dense.cached | 130.464 | 101.639 | -22.1% |

The flat fixture has five uniform sections. Mixed has eight sections with 128 seeded block changes each. Dense has 24 sections of randomized blocks and biomes. Before the 768-byte cutoff, the flat pool test regressed by 4.3% without client caching and 7.5% with it. Both arms now run PHP for this fixture. Small differences reflect run-to-run variation. For non-cached dense chunks most time is still spent in native compression.

Isolated measurements in the calling thread, microseconds per operation. Payload measures snapshot conversion. Batch and cached include the task constructor, worker code and completion without thread scheduling.

| Case | PHP us | Module loaded us | Change |
|---|---:|---:|---:|
| mixed.snapshot | 10.287 | 10.119 | -1.6% |
| mixed.payload | 11.104 | 1.476 | -86.7% |
| mixed.batch | 94.554 | 80.005 | -15.4% |
| mixed.cached | 34.832 | 23.328 | -33.0% |
| dense.snapshot | 19.185 | 18.780 | -2.1% |
| dense.payload | 37.561 | 4.805 | -87.2% |
| dense.batch | 567.325 | 526.941 | -7.1% |
| dense.cached | 78.174 | 45.639 | -41.6% |
