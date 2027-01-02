# Optional blast extension

Casts the 1352 rays of an explosion and the exposure rays of every entity around it. `blast_rays()` and `blast_exposure()` replace `Explosion::castRays()` and `Explosion::getExposure()`, which hold the reference implementation and run without the module. With the same Mt19937 seed both return the same blocks in the same order. There is no state between calls. Sections are read through a callback for each explosion, and `Explosion` passes the current blast resistances, so plugins may still change them. Keep both implementations in step, and use new function names for incompatible changes.

## Install and test

Match PHP ABI, architecture, debug and thread-safety flags before enabling a custom binary. Check with `php --ri blast`. Remove the extension directive and restart to revert to PHP.

* Linux with matching PHP development tools, from this directory run `phpize && ./configure --enable-blast && make -j2`. Load modules/blast.so.
* Windows from an x64 Developer Command Prompt with clang-cl and lld-link on PATH, run `build.cmd C:\sdk\php-8.5.14-devel-vs17-x64`. Load php_blast.dll. config.w32 is also provided for in-tree builds.
* From the repository root with Composer dependencies, run `php -d extension=/absolute/path/to/blast.so vendor/bin/phpunit --bootstrap vendor/autoload.php native/blast/NativeBlastTest.php tests/phpunit/world/ExplosionTest.php`. ExplosionTest also runs without the module. Its expected values were measured on the official dedicated server 1.26.66.

## Radius and crater size

A ray loses `(resistance / 5 + 0.3) * 0.3` at each step inside a block, and 0.225 more at each step anywhere. In stone a radius of 4 and one of 8 both break the same 26 blocks around the source, like in vanilla. Above 8 the next layers break in steps. Softer blocks follow the radius more closely.

| Radius | Stone | Dirt |
|---:|---:|---:|
| 4 | 26 | 242 |
| 8 | 26 | 1149 |
| 10 | 80 | - |
| 12 | 115 | 2854 |
| 16 | 215 | 5472 |
| 20 | 323 | - |

## Windows measurements

A cube of TNT blocks on a dirt floor, all ignited by one of them, i7-13700K, PHP 8.5.14 TS, no players. Time spent in World::doTick() until the last explosion.

| Version | TNT | Total ms | Worst tick ms |
|---|---:|---:|---:|
| Before | 216 | 2930 | 446 |
| After, without the module | 216 | 2182 | 240 |
| Before | 1000 | 15077 | 2131 |
| After | 1000 | 1211 to 1300 | 60 |
| After | 2744 | 2702 | 132 |

The official server peaks at 84 ms with 1000 TNT. With a connected client, 1000 TNT keep an average of 20 TPS and the longest interval between two ticks is 69 to 90 ms.
