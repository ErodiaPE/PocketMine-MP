# World generation

Extract the [recommended PHP 8.5 package](https://github.com/ErodiaPE/PHP-Binaries/releases/tag/pm5-latest) for Windows x64 or Linux x86-64 (glibc) next to `PocketMine-MP.phar`. Keep the entire `bin` folder, including its `php.ini`. Start the server normally. No plugin or Java installation is needed for Bedrock generation.

On a fresh installation, `server.properties` uses `level-type=overworld`. For new worlds, `DEFAULT` and omitted generators also select the Bedrock Overworld when worldgen is available. The saved generator name is `vanilla`. Use `level-type=normal` to opt into the original terrain. Existing worlds retain their saved generator, including legacy worlds marked `default`. To try the new terrain on an existing server, choose an unused `level-name` and set `level-type=overworld`.

Without worldgen, automatic selection falls back to `normal`. An explicit or saved native generator still requires the module, so missing extensions cannot silently change terrain.

The `void` generator is part of this PocketMine build. It leaves every block empty, including the spawn column. Use spectator or flight mode to avoid falling.

Check the bundled [worldgen PHP extension](https://github.com/ErodiaPE/ext-worldgen/releases/tag/0.1.5) with `bin/php7/bin/php --ri worldgen` or `bin\php\php.exe --ri worldgen`.

## If startup asks for worldgen.terraform_dir

For a new Bedrock world, set `level-type=overworld` in `server.properties`. Check the entry for the same folder under `worlds` in `pocketmine.yml`. An explicit `generator: terraform` there takes precedence. Change it to `generator: overworld` for a new Bedrock world. Existing Terraform worlds need their original generator. Keep their folders intact and install the engine, or use an unused world name and remove the old autoload entry from the configuration.

To use Terraform, stop the server, set `JAVA_HOME` to a 64-bit JDK 21 and run `install-terraform.cmd` on Windows or `./install-terraform.sh` on Linux from the complete package. This downloads Gradle and the Java dependencies, builds the engine under `terraform-setup/terraform/build/engine` and sets `worldgen.terraform_dir` in the bundled `php.ini`. Keep `JAVA_HOME` set when starting the server. If you move the server, update that absolute path. For a standalone PHAR or a custom PHP installation, follow the [manual setup instructions](https://github.com/ErodiaPE/ext-worldgen/blob/0.1.5/INSTALL.md).

## Additional worlds

Merge the entries you need into the existing `worlds` section in `pocketmine.yml`. Pick new world names. Saved chunks and settings are retained on reload.

```yaml
worlds:
  bedrock:
    generator: overworld
    seed: 236621124415672384
  underworld:
    generator: vanilla_nether
    preset: "structures=false"
  islands:
    generator: vanilla_end
  mountains:
    generator: terraform
    preset: "structures=true"
  empty:
    generator: void
```

The four extension generators enable structures by default. Switching structures off leaves natural decoration enabled. The existing `normal` and `nether` generators are unchanged.

Generation covers block layers and biomes. Bedrock terrain has known differences from BDS. TerraformGenerator is experimental and supports small structures. Large structures requiring live Bukkit post-processing, entities, loot and portal behaviour are outside this integration. See the [limits and licensing notes](https://github.com/ErodiaPE/ext-worldgen/tree/0.1.5#generation-limits).

## Flight and view distance

Crossing a chunk boundary in flight refreshes the view promptly. Rapid crossings are grouped within three ticks. The default configuration keeps bursts disabled. To try the larger initial view budget, set `chunk-sending.per-tick` to 8 and `chunk-sending.burst-per-tick` to 32. With both tick usage measures below 60%, this allows up to 32 requests when more than 64 chunks are queued and up to 16 otherwise. Requests already in flight count towards those limits.

In local single-player simulations at view distance 16 this reduced the initial view time. At four blocks per tick the 95th percentile of the server-side packet preparation delay increased from 168 to 179 ms. Keep the burst limit at 16 if prioritizing fast flight. The larger Overworld cache requires an extension build newer than 0.1.4.
