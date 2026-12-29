# Bedrock block and item coverage

This audit uses the Bedrock 26.70 data bundled with `axolotl-pm/bedrock-data` 6.11.0
(`f02aa5bd4d07417e04e51f51ab0f21a7b6785263`). The baseline is ErodiaPE/PocketMine-MP
`81af752f42288b8641475da0acc7c77883f42915`. The same audit ran against both source trees.

[Browse the alphabetical block list](bedrock-blocks.md) for all 233 new names and the
four previously incomplete names. Each entry links to the implementation and describes
what it does in game. The [generated block registry](../generated/block/VanillaBlocks.php)
lists every public factory, including existing blocks.

## How to reproduce

Install the dependencies from the lock file and run these commands from the repository root.

```sh
php -d memory_limit=1G tools/audit-bedrock-coverage.php > bedrock-coverage.json
php -d memory_limit=1G vendor/bin/phpunit tests/phpunit/data/bedrock/BedrockCoverageTest.php
```

To audit an older revision, copy the audit script into its `tools/` directory and run it with
that revision's dependencies. Compare the data versions before comparing totals.

| Check | Baseline | Updated |
| --- | ---: | ---: |
| Block names with no readable states out of 1,507 | 233 | 0 |
| Block names with some unreadable states | 4 | 0 |
| Failed block states out of 25,047 | 3,991 | 0 |
| States rewritten in a different form | 5,507 | 5,604 |
| Unresolved current item names outside the block map | 254 | 0 |
| Failed legacy item variants out of 522 | 192 | 0 |
| Unreadable creative entries out of 2,256 | 516 | 0 |
| Unreadable creative group icons out of 92 | 14 | 0 |

All 25,047 input states produce a valid palette entry and resolve back to the same PocketMine
runtime state. Of these, 19,443 preserve their name and typed properties. The remaining 5,604
across 223 names are normalized. For example, 4,680 are combinations of properties on hanging
signs. Others include unused halves on double slabs, growth values beyond the visible number
of petals, mushroom bits, signal strengths and deprecated block names. World conversion can
change these values. The JSON lists the affected properties and destination names under
`blocks.normalised`. The literal palette entry `minecraft:unknown` is separate from the
handling of unsupported or custom blocks.

The four previously partial names were cauldrons, red and brown mushroom blocks and mushroom
stems. The item dictionary has 638 entries outside the block map. Of those, 591 have direct
deserializers, 46 are old names with metadata variants and `minecraft:air` denotes an empty
stack. The tests check the 591 default items, all 522 legacy variants and every creative entry
and icon through the network converter. Technical block states and old item names are not
necessarily individual command aliases.

## Reference comparison

The generated registries retain all 849 public block factories and 326 item factories in
[Iridia stable at 270721c](https://github.com/Iridia-Bedrock/axolotl-pm/tree/270721cf0c7e6bcc2b4cc15650388ee9379db8f2).
Erodia now has 969 block factories and 578 item factories. These counts differ from the
palette because one factory can represent many variants. No existing Erodia block or item
type ID changed. Numeric IDs differ between the forks, so plugins should use named
factories and constants. Erodia represents poplar hanging signs with three placement types
and a single item, just like its other hanging signs.

`VanillaBlocks::getAll()` and `VanillaItems::getAll()` now return entries sorted by
uppercase factory name. This changes iteration order for plugins. Use factory names
or type IDs instead of positional indices. The sort runs once after delayed factories
have initialized. The creative inventory follows the original Bedrock group order.


* [Creative inventory change](https://github.com/Iridia-Bedrock/axolotl-pm/commit/270721cf0c7e6bcc2b4cc15650388ee9379db8f2).
  Group layout is shared. Translated packets are cached by language and forced-language
  mode for the standard converter. Sessions using custom converters build their own packets.
* [Pickup fairness](https://github.com/Iridia-Bedrock/axolotl-pm/commit/9bcc14e5eb3a76250daa58ccf885812471384934)
  and [random selection](https://github.com/Iridia-Bedrock/axolotl-pm/commit/70a2c77c46bfdc7ed5e55e72457f3028c31710d6).
  The world collects collisions during the entity tick, flushes movement, then gives the
  nearest eligible player the first chance to collect the drop. Only equal distances are
  randomized. A cancelled event or full survival inventory can pass the drop to the next
  player. The pickup event runs later in the tick than before.
* The [sapling audit](audit-saplings.md) compares tree shapes, growth stages and obstacles with Bedrock samples.
  It supports single trees, 2×2 spruce and jungle, mandatory 2×2 dark and pale oak,
  cherry, poplar and planted or hanging mangrove propagules. [Leaf drops](https://minecraft.wiki/w/Leaves)
  and [propagule composting](https://minecraft.wiki/w/Mangrove_Propagule) informed the drop and compost tables.
* Copper weathering uses a four-block Manhattan neighbourhood and the probabilities used by
  [Dragonfly](https://github.com/df-mc/dragonfly/blob/0c07324ab0b81a36fd4db54c55d3ed72ebc403cb/server/block/oxidizable.go).
  Wax prevents weathering. Doors and paired chests synchronize changes. Powered shelves
  support [hotbar swaps](https://www.minecraft.net/ko-kr/article/test-the-copper-golem-statue-and-the-shelf-block).

## Gameplay coverage and outstanding work

This audit checks persistence, registry coverage and network conversion. It cannot certify
full Bedrock Dedicated Server behaviour. These are the main functional boundaries for testing.

| Family | Available | Still incomplete or unverified |
| --- | --- | --- |
| Saplings, foliage, moss and plants | Growth, bone meal, support checks, potted saplings, drops and composting | Exact tree shapes, biome generation, natural distribution, growth timings and waterlogged growth |
| Building blocks | Wall connections, stairs, slabs, colours, minerals, icicles and sulfur spikes with natural growth | Exact collision shapes, growth timing and melting rules |
| Water and movement | Second-layer waterlogging, bubble columns, honey, scaffolding, leather boots on powder snow, slime and Nether lava flow | Client movement, freezing and fluid edge cases |
| Storage and archaeology | Paired copper chests, shelves, decorated pots and sherds, brushing saved items or rolling seven archaeology tables | Custom loot tables, identical seeded Bedrock rolls, animations and timing |
| Redstone | Dust, directional power, torch inversion, repeater delays and locks, comparators, observers, lamps, doors, gates, shelves, copper bulbs, tripwire, powered rails, daylight and targets | All Bedrock update order rules, timing edge cases, torch burnout and long-running clocks |
| Pistons | Extension, sticky retraction, up to 12 full blocks, adhesion and separation of slime and honey | Occupied destinations, container movement, breaking fragile blocks and continuous animation |
| Hoppers | Always active, including with a saved toggle bit or an adjacent power source. Container transfers, ground item pickup, furnace and brewing slots, decorated pots and composters | Redstone locking is intentionally disabled. Minecart inventories and exact Bedrock update order remain unsupported. |
| Automation | Manual dispensers, droppers, crafter recipes, grindstone transactions and anvil repairs, renaming and enchantments | Other dispenser actions, recipe coverage and client menus |
| Sculk and conduits | Vibrations, wool occlusion, calibrated filtering, shrieker, catalyst spread from nearby deaths, frame detection and Conduit Power in water | Warden, exact spread patterns, rain exposure and hostile mob targeting |
| Trials and vaults | Participant tracking, waves of supported mobs, cooldowns, key checks, per-player claims and configured rewards | BDS loot tables, all trial entities and their AI |
| Animals and growing entities | [Dried ghast hydration, hatching and growth](audit-dried-ghast.md), egg, nest, hive, creaking heart and statue block states | Adult Happy Ghast riding, other mob lifecycles, pollination and entity AI |
| Commands, structures, Education, End | Placement or saved representation according to the block type, including preserved block entity fields | Command execution and editing, jigsaw generation, structure editing, Education restrictions and dimension travel |
| Items | Equipment, spawn eggs, records, buckets, potion cauldrons, tipped arrows, bundles and dyeing | Unsupported mob types, unusual inventory layouts and client prediction |

## Exploration, equipment and movement

* A compass can bind to a lodestone. Tracking survives a restart. A replacement lodestone
  gets its own handle. Tracking requests do not force distant chunks to load.
* [Rod, map, bucket and ice ball interactions](audit-interactions-26.70.md) were checked with simulated players.
  Standard and locator maps persist explored terrain. Rendering uses loaded chunks, scale
  zero and a simplified palette. Locator maps show the holder. Cartography operations and
  additional player markers remain outstanding.
* Armor stands save their pose and equipment in both hands and all four armor slots.
  A name tag consumes the interaction before equipment can move.
* Bundles support one transfer per request, nested contents, dyeing and dropping.
  Server-side slot checks reject stale transfers. Client behaviour still needs testing.
* [Boat seats and mace impacts](audit-boat-mace.md) use measurements from Bedrock 1.26.70.3.
  Boats and chest boats use server movement. For elytra, the client reports movement.
  The server validates gliding, wears the wings and controls rocket boosts. Wind charges
  apply knockback and protect the launch height on landing. Flight and impact tuning
  still need testing with a Bedrock client.
* Sneak and use a dispenser with an empty hand to trigger one action. It can launch
  projectiles, use buckets and bone meal, prime TNT or equip nearby targets.

## Hopper behaviour on Erodia

* A hopper can push one item and pull one item in the same update. A successful transfer starts an
  eight-tick cooldown. An empty receiving hopper also waits before forwarding the item.
* Idle hoppers listen for nearby inventory changes, item contact and block updates. They do not
  poll for entities. When many idle hoppers wake in a single world tick, groups of 64 start on
  successive ticks within one eight-tick interval. Normal transfers keep their cadence.
* Item pickup offers only the quantity that fits to `BlockItemPickupEvent`. Event handlers
  can cancel a pickup or redirect the offered items. The original stack is reserved until the
  pickup finishes, and the block and stack are checked again after the event.
* The tests in `tests/phpunit/block/Hopper*Test.php` exercise transfer order, saved cooldowns,
  item counts and tags, chunk boundaries, plugin callbacks and pickup competition.

## Implementation notes

* `VanillaBlocksInputs` and `VanillaItemsInputs` define the public factory inputs. Regenerate
  their wrappers with `php build/codegen/registry-interface.php src generated`.
  Plain materials and templates continue to use `Item`. Specialized types use the
  PocketMine base classes. The 91 spawn eggs expose their Bedrock entity IDs. The shared
  mob factory supports zombies, squid, Happy Ghasts and villagers. Using an unsupported egg leaves the
  stack unchanged.
* The block entities expose typed accessors for the fields they handle. They keep unknown
  saved fields where supported and restrict the data sent to clients. Importing a command
  block never runs its saved command.
* Trial spawners can be configured through `tile\TrialSpawner::setEntityTypeId()` and
  `setRewards()`. Vaults use `tile\Vault::setKey()` and `setRewards()`. Imported loot
  table references are not treated as resolved item stacks.
* The [Bedrock redstone guide](https://learn.microsoft.com/en-us/minecraft/creator/documents/redstoneguide?view=minecraft-bedrock-stable),
  [repeaters](https://minecraft.wiki/w/Redstone_Repeater), [observers](https://minecraft.wiki/w/Observer)
  and [conduits](https://minecraft.wiki/w/Conduit) informed the implementation.
  The world deduplicates delayed block updates by due tick. Dispenser, dropper and crafter
  tiles persist pending pulses as remaining game ticks in `PMMP_RedstonePulses`. A block
  item cannot carry those actions to a new location.

Test major world upgrades on a copy. Inspect normalized states, container contents and
plugin pickup handlers. Validate two simultaneous Bedrock clients using different languages
and repeat contested pickups with the players joining in both orders.
