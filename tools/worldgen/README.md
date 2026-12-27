# World generation

The `void` generator is part of this PocketMine build. It leaves every block empty, including the spawn column. Use spectator or flight mode to avoid falling.

The other four generators use the [worldgen PHP extension](https://github.com/ErodiaPE/ext-worldgen/releases/tag/0.1.4). Install the module matching the server's PHP version, platform and thread-safe ABI. Load it in the server's PHP configuration and verify it with `php --ri worldgen`. For `terraform`, also [install the optional Java 21 engine](https://github.com/ErodiaPE/ext-worldgen/blob/0.1.4/INSTALL.md). No standalone generation service is required.

Merge the entries you need into the existing `worlds` section in `pocketmine.yml`. Pick new world names. Saved chunks and settings are retained on reload.

```yaml
worlds:
  bedrock:
    generator: vanilla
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

Generation covers block layers and biomes. Bedrock terrain has known differences from BDS. TerraformGenerator is experimental and supports small structures. Large structures requiring live Bukkit post-processing, entities, loot and portal behaviour are outside this integration. See the [limits and licensing notes](https://github.com/ErodiaPE/ext-worldgen/tree/0.1.4#generation-limits).

## Flight and view distance

Crossing a chunk boundary in flight refreshes the view promptly. Rapid crossings are grouped within three ticks. The default configuration keeps bursts disabled. To try the larger initial view budget, set `chunk-sending.per-tick` to 8 and `chunk-sending.burst-per-tick` to 32. With both tick usage measures below 60%, this allows up to 32 requests when more than 64 chunks are queued and up to 16 otherwise. Requests already in flight count towards those limits.

In local single-player simulations at view distance 16 this reduced the initial view time. At four blocks per tick the 95th percentile of the server-side packet preparation delay increased from 168 to 179 ms. Keep the burst limit at 16 if prioritizing fast flight. The larger Overworld cache requires an extension build newer than 0.1.4.
