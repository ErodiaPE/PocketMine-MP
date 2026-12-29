# Bedrock 26.70 block changes

These 237 Bedrock names account for the 3,991 states that previously failed to load.
Of these, 233 names had no readable states and four had incomplete state coverage.
Each link opens the PocketMine implementation used for that name. Shared classes handle
variants such as colours and oxidation. The creative inventory keeps its Bedrock groups.

All rows passed the [palette round-trip test](../tests/phpunit/data/bedrock/BedrockCoverageTest.php).
The gameplay column describes the implemented scope. It does not certify every interaction
against a Bedrock client. See [coverage and limitations](bedrock-coverage.md) and the
[complete factory list](../generated/block/VanillaBlocks.php).

## Newly readable blocks

Names omit the `minecraft:` namespace. The state count includes every palette combination.

| Bedrock name | States | PocketMine factory | Gameplay and limitations |
| --- | ---: | --- | --- |
| `acacia_shelf` | 32 | [`ACACIA_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `allow` | 1 | [`ALLOW()`](../src/block/Opaque.php) | Education block representation. No build permissions. |
| `bamboo_shelf` | 32 | [`BAMBOO_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `bee_nest` | 24 | [`BEE_NEST()`](../src/block/BeeNest.php) | Harvest honey or honeycomb. Bee spawning and pollination are missing. |
| `beehive` | 24 | [`BEEHIVE()`](../src/block/Beehive.php) | Harvest honey or honeycomb. Bee spawning and pollination are missing. |
| `birch_shelf` | 32 | [`BIRCH_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `black_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `black_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `black_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `black_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `black_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `black_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `blue_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `blue_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `blue_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `blue_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `blue_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `blue_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `border_block` | 162 | [`BORDER_BLOCK()`](../src/block/Wall.php) | Wall shape. No Education boundary enforcement. |
| `brittle_ice` | 4 | [`BRITTLE_ICE()`](../src/block/BrittleIce.php) | Cracks on landing. Exact Bedrock thresholds unverified. |
| `brown_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `brown_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `brown_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `brown_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `brown_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `brown_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `bubble_column` | 2 | [`BUBBLE_COLUMN()`](../src/block/BubbleColumn.php) | Changes vertical motion and updates with the supporting block. |
| `bush` | 1 | [`BUSH()`](../src/block/Bush.php) | Plant support, drops and bone meal interaction. |
| `calcite_double_slab` | 2 | [`CALCITE_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `calcite_pillar` | 3 | [`CALCITE_PILLAR()`](../src/block/SimplePillar.php) | Axis placement and standard breaking. |
| `calcite_slab` | 2 | [`CALCITE_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `calcite_stairs` | 40 | [`CALCITE_STAIRS()`](../src/block/Stair.php) | Stair orientation, shape and collision. |
| `calcite_wall` | 162 | [`CALCITE_WALL()`](../src/block/Wall.php) | Wall connections and collision. |
| `calibrated_sculk_sensor` | 12 | [`CALIBRATED_SCULK_SENSOR()`](../src/block/CalibratedSculkSensor.php) | Vibration detection and directional frequency filtering. |
| `camera` | 1 | [`CAMERA()`](../src/block/Opaque.php) | Block representation. No photo capture. |
| `chain_command_block` | 12 | [`CHAIN_COMMAND_BLOCK()`](../src/block/CommandBlock.php) | Orientation and saved commands. No command execution. |
| `chalkboard` | 16 | [`CHALKBOARD()`](../src/block/Chalkboard.php) | Orientation and saved data. No Education editing interface. |
| `cherry_sapling` | 2 | [`CHERRY_SAPLING()`](../src/block/Sapling.php) | Tree growth, bone meal and growth events. |
| `cherry_shelf` | 32 | [`CHERRY_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `chiseled_packed_ice` | 1 | [`CHISELED_PACKED_ICE()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `chiseled_soulshale` | 1 | [`CHISELED_SOULSHALE()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `client_request_placeholder_block` | 1 | [`CLIENT_REQUEST_PLACEHOLDER_BLOCK()`](../src/block/Transparent.php) | Technical placeholder only. |
| `closed_eyeblossom` | 1 | [`CLOSED_EYEBLOSSOM()`](../src/block/Eyeblossom.php) | Opens at night and closes by day. |
| `command_block` | 12 | [`COMMAND_BLOCK()`](../src/block/CommandBlock.php) | Orientation and saved commands. No command execution. |
| `composter` | 9 | [`COMPOSTER()`](../src/block/Composter.php) | Composting, bone meal collection and comparator output. |
| `conduit` | 1 | [`CONDUIT()`](../src/block/ConduitBlock.php) | Frame and water checks, Conduit Power. No attacks or rain detection. |
| `copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `crafter` | 48 | [`CRAFTER()`](../src/block/Crafter.php) | Recipe matching, triggered crafting, output and disabled slots. |
| `creaking_heart` | 18 | [`CREAKING_HEART()`](../src/block/CreakingHeart.php) | Activation and axis states. No creaking mob. |
| `crimson_shelf` | 32 | [`CRIMSON_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `cyan_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `cyan_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `cyan_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `cyan_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `cyan_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `cyan_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `dark_oak_shelf` | 32 | [`DARK_OAK_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `decorated_pot` | 4 | [`DECORATED_POT()`](../src/block/DecoratedPot.php) | Storage, sherds, breaking and projectile hits. |
| `deny` | 1 | [`DENY()`](../src/block/Opaque.php) | Education block representation. No build restrictions. |
| `deprecated_anvil` | 4 | [`ANVIL()`](../src/block/Anvil.php) | Legacy input. Writes the modern equivalent. |
| `deprecated_purpur_block_1` | 3 | [`PURPUR_PILLAR()`](../src/block/SimplePillar.php) | Legacy input. Writes the modern equivalent. |
| `deprecated_purpur_block_2` | 3 | [`PURPUR_PILLAR()`](../src/block/SimplePillar.php) | Legacy input. Writes the modern equivalent. |
| `dispenser` | 12 | [`DISPENSER()`](../src/block/Dispenser.php) | Sneak with an empty hand to dispense once. Supports projectiles, fertilizer, buckets, TNT and equipment. Other items eject. |
| `dried_ghast` | 16 | [`DRIED_GHAST()`](../src/block/DriedGhast.php) | Waterlogging starts a persistent [hydration and hatching cycle](audit-dried-ghast.md). Removing water reverses hydration. |
| `dripstone_block` | 1 | [`DRIPSTONE_BLOCK()`](../src/block/DripstoneBlock.php) | Supports pointed dripstone and supplies water from above. |
| `dropper` | 12 | [`DROPPER()`](../src/block/Dropper.php) | Moves one item into a compatible inventory or ejects it. |
| `end_gateway` | 1 | [`END_GATEWAY()`](../src/block/EndPortal.php) | Portal or gateway data. No dimension travel. |
| `end_portal` | 1 | [`END_PORTAL()`](../src/block/EndPortal.php) | Portal or gateway data. No dimension travel. |
| `exposed_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `exposed_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `firefly_bush` | 1 | [`FIREFLY_BUSH()`](../src/block/FireflyBush.php) | Plant support, drops and bone meal interaction. |
| `frog_spawn` | 1 | [`FROG_SPAWN()`](../src/block/FrogSpawn.php) | Floats on a water source. No tadpole hatching. |
| `golden_dandelion` | 1 | [`GOLDEN_DANDELION()`](../src/block/Flower.php) | Standard flower placement and drops. |
| `gray_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `gray_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `gray_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `gray_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `gray_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `gray_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `green_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `green_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `green_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `green_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `green_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `green_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `grindstone` | 16 | [`GRINDSTONE()`](../src/block/Grindstone.php) | Repair, disenchantment and experience via inventory transactions. |
| `honey_block` | 1 | [`HONEY_BLOCK()`](../src/block/HoneyBlock.php) | Landing and sliding effects, piston adhesion. |
| `ice_crystal` | 6 | [`ICE_CRYSTAL()`](../src/block/IceCrystal.php) | Directional placement and support checks. |
| `icicle` | 20 | [`ICICLE()`](../src/block/Icicle.php) | Spike placement, shape and natural growth from packed ice in low light. |
| `jigsaw` | 24 | [`JIGSAW()`](../src/block/Jigsaw.php) | Orientation and saved settings. No structure assembly. |
| `jungle_shelf` | 32 | [`JUNGLE_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `kelp` | 26 | [`KELP()`](../src/block/Kelp.php) | Underwater placement and growth, including bone meal. |
| `leaf_litter` | 32 | [`LEAF_LITTER()`](../src/block/LeafLitter.php) | Layer count, orientation and placement. |
| `light_blue_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `light_blue_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `light_blue_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `light_blue_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `light_blue_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `light_blue_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `light_gray_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `light_gray_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `light_gray_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `light_gray_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `light_gray_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `light_gray_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `lime_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `lime_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `lime_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `lime_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `lime_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `lime_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `lodestone` | 1 | [`LODESTONE()`](../src/block/Lodestone.php) | Compass binding and persistent tracking. Replacing the block retires its handle. |
| `magenta_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `magenta_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `magenta_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `magenta_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `magenta_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `magenta_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `mangrove_propagule` | 10 | [`MANGROVE_PROPAGULE()`](../src/block/MangrovePropagule.php) | Hanging maturation, planting and mangrove growth. |
| `mangrove_shelf` | 32 | [`MANGROVE_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `moss_block` | 1 | [`MOSS_BLOCK()`](../src/block/MossBlock.php) | Bone meal growth. Natural distribution unverified. |
| `moss_carpet` | 1 | [`MOSS_CARPET()`](../src/block/MossCarpet.php) | Carpet placement and support. |
| `moving_block` | 1 | [`MOVING_BLOCK()`](../src/block/MovingBlock.php) | Preserved moving-block data. No continuous piston animation. |
| `oak_shelf` | 32 | [`OAK_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `observer` | 12 | [`OBSERVER()`](../src/block/Observer.php) | Pulses when its observed face changes. |
| `open_eyeblossom` | 1 | [`OPEN_EYEBLOSSOM()`](../src/block/Eyeblossom.php) | Opens at night and closes by day. |
| `orange_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `orange_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `orange_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `orange_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `orange_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `orange_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `oxidized_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `oxidized_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `packed_ice_brick_double_slab` | 2 | [`PACKED_ICE_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `packed_ice_brick_slab` | 2 | [`PACKED_ICE_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `packed_ice_brick_stairs` | 40 | [`PACKED_ICE_BRICK_STAIRS()`](../src/block/Stair.php) | Stair orientation, shape and collision. |
| `packed_ice_brick_wall` | 162 | [`PACKED_ICE_BRICK_WALL()`](../src/block/Wall.php) | Wall connections and collision. |
| `packed_ice_bricks` | 1 | [`PACKED_ICE_BRICKS()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `pale_hanging_moss` | 2 | [`PALE_HANGING_MOSS()`](../src/block/PaleHangingMoss.php) | Support, tip updates and bone meal. |
| `pale_moss_block` | 1 | [`PALE_MOSS_BLOCK()`](../src/block/MossBlock.php) | Bone meal growth. Natural distribution unverified. |
| `pale_moss_carpet` | 162 | [`PALE_MOSS_CARPET()`](../src/block/PaleMossCarpet.php) | Wall connections, support and placement. |
| `pale_oak_sapling` | 2 | [`PALE_OAK_SAPLING()`](../src/block/Sapling.php) | Requires a 2×2 square for tree growth. Supports bone meal. |
| `pale_oak_shelf` | 32 | [`PALE_OAK_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `pink_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `pink_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `pink_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `pink_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `pink_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `pink_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `piston` | 6 | [`PISTON()`](../src/block/Piston.php) | Moves up to 12 compatible blocks. No tile or entity movement. |
| `piston_arm_collision` | 6 | [`PISTON_ARM_COLLISION()`](../src/block/PistonArmCollision.php) | Piston head collision and removal with the base. |
| `pointed_dripstone` | 10 | [`POINTED_DRIPSTONE()`](../src/block/PointedDripstone.php) | Thickness, support, falls and growth. Falling damage is simplified. |
| `polished_calcite` | 1 | [`POLISHED_CALCITE()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `polished_calcite_brick_double_slab` | 2 | [`POLISHED_CALCITE_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `polished_calcite_brick_slab` | 2 | [`POLISHED_CALCITE_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `polished_calcite_brick_stairs` | 40 | [`POLISHED_CALCITE_BRICK_STAIRS()`](../src/block/Stair.php) | Stair orientation, shape and collision. |
| `polished_calcite_brick_wall` | 162 | [`POLISHED_CALCITE_BRICK_WALL()`](../src/block/Wall.php) | Wall connections and collision. |
| `polished_calcite_bricks` | 1 | [`POLISHED_CALCITE_BRICKS()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `polished_calcite_double_slab` | 2 | [`POLISHED_CALCITE_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `polished_calcite_slab` | 2 | [`POLISHED_CALCITE_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `polished_calcite_stairs` | 40 | [`POLISHED_CALCITE_STAIRS()`](../src/block/Stair.php) | Stair orientation, shape and collision. |
| `polished_calcite_wall` | 162 | [`POLISHED_CALCITE_WALL()`](../src/block/Wall.php) | Wall connections and collision. |
| `poplar_sapling` | 2 | [`POPLAR_SAPLING()`](../src/block/Sapling.php) | Tree growth, bone meal and growth events. |
| `poplar_shelf` | 32 | [`POPLAR_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `powder_snow` | 1 | [`POWDER_SNOW()`](../src/block/PowderSnow.php) | Entity collision and bucket handling. Freezing parity unverified. |
| `purple_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `purple_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `purple_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `purple_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `purple_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `purple_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `red_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `red_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `red_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `red_shrub` | 1 | [`RED_SHRUB()`](../src/block/Flower.php) | Standard flower placement and drops. |
| `red_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `red_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `red_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `repeating_command_block` | 12 | [`REPEATING_COMMAND_BLOCK()`](../src/block/CommandBlock.php) | Orientation and saved commands. No command execution. |
| `scaffolding` | 32 | [`SCAFFOLDING()`](../src/block/Scaffolding.php) | Placement, stability, collapse and climbing. |
| `sculk_catalyst` | 2 | [`SCULK_CATALYST()`](../src/block/SculkCatalyst.php) | Spends experience from nearby deaths to spread sculk and veins in loaded terrain. |
| `sculk_sensor` | 3 | [`SCULK_SENSOR()`](../src/block/SculkSensor.php) | Vibration detection, redstone output and cooldown. |
| `sculk_shrieker` | 4 | [`SCULK_SHRIEKER()`](../src/block/SculkShrieker.php) | Shriek and cooldown. No Warden spawning. |
| `sculk_vein` | 64 | [`SCULK_VEIN()`](../src/block/SculkVein.php) | Face state, placement and natural spread onto supported faces. |
| `seagrass` | 3 | [`SEAGRASS()`](../src/block/Seagrass.php) | Underwater support and bone meal. |
| `shelf_mushroom` | 8 | [`SHELF_MUSHROOM()`](../src/block/ShelfMushroom.php) | Side placement and age changes. |
| `short_dry_grass` | 1 | [`SHORT_DRY_GRASS()`](../src/block/ShortDryGrass.php) | Plant support, drops and bone meal interaction. |
| `sniffer_egg` | 3 | [`SNIFFER_EGG()`](../src/block/SnifferEgg.php) | Cracking states. No sniffer spawning. |
| `snow_brick_double_slab` | 2 | [`SNOW_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `snow_brick_slab` | 2 | [`SNOW_BRICK_SLAB()`](../src/block/Slab.php) | Slab placement and matching half combination. |
| `snow_brick_stairs` | 40 | [`SNOW_BRICK_STAIRS()`](../src/block/Stair.php) | Stair orientation, shape and collision. |
| `snow_brick_wall` | 162 | [`SNOW_BRICK_WALL()`](../src/block/Wall.php) | Wall connections and collision. |
| `snow_bricks` | 1 | [`SNOW_BRICKS()`](../src/block/Opaque.php) | Standard solid block placement and breaking. |
| `spruce_shelf` | 32 | [`SPRUCE_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `sticky_piston` | 6 | [`STICKY_PISTON()`](../src/block/StickyPiston.php) | Moves up to 12 compatible blocks. No tile or entity movement. |
| `sticky_piston_arm_collision` | 6 | [`STICKY_PISTON_ARM_COLLISION()`](../src/block/StickyPistonArmCollision.php) | Piston head collision and removal with the base. |
| `straw_bed` | 16 | [`STRAW_BED()`](../src/block/StrawBed.php) | Bed placement and interaction without dye variants. |
| `structure_block` | 6 | [`STRUCTURE_BLOCK()`](../src/block/StructureBlock.php) | Saved mode and settings. No structure editor. |
| `sulfur_spike` | 10 | [`SULFUR_SPIKE()`](../src/block/SulfurSpike.php) | Natural growth from sulfur, including stalagmites below the tip. |
| `suspicious_gravel` | 8 | [`SUSPICIOUS_GRAVEL()`](../src/block/SuspiciousGravel.php) | Brushing, saved items and one-time rolls for supported archaeology loot tables. |
| `suspicious_sand` | 8 | [`SUSPICIOUS_SAND()`](../src/block/SuspiciousSand.php) | Brushing, saved items and one-time rolls for supported archaeology loot tables. |
| `tall_dry_grass` | 1 | [`TALL_DRY_GRASS()`](../src/block/TallDryGrass.php) | Plant support, drops and bone meal interaction. |
| `target` | 1 | [`TARGET()`](../src/block/Target.php) | Projectile hit position determines signal strength and reset. |
| `trial_spawner` | 12 | [`TRIAL_SPAWNER()`](../src/block/TrialSpawner.php) | Waves for supported mobs, cooldown and configured rewards. |
| `turtle_egg` | 12 | [`TURTLE_EGG()`](../src/block/TurtleEgg.php) | Egg count, cracking and trampling. No turtle spawning. |
| `unknown` | 1 | [`UNKNOWN()`](../src/block/UnknownBedrockBlock.php) | Technical palette entry. No drops. |
| `vault` | 32 | [`VAULT()`](../src/block/Vault.php) | Key checks, per-player claims and configured rewards. |
| `warped_shelf` | 32 | [`WARPED_SHELF()`](../src/block/Shelf.php) | Inventory and powered hotbar swaps. |
| `waxed_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `waxed_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `waxed_exposed_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `waxed_exposed_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `waxed_oxidized_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `waxed_oxidized_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `waxed_weathered_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `waxed_weathered_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `weathered_copper_chest` | 4 | [`COPPER_CHEST()`](../src/block/CopperChest.php) | Storage, pairing, oxidation and waxing. |
| `weathered_copper_golem_statue` | 4 | [`COPPER_GOLEM_STATUE()`](../src/block/CopperGolemStatue.php) | Pose changes, oxidation and waxing. No golem AI. |
| `white_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `white_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `white_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `white_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `white_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `white_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |
| `wildflowers` | 32 | [`WILDFLOWERS()`](../src/block/FlowerPatch.php) | Layer count, orientation and placement. |
| `yellow_concrete_double_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `yellow_concrete_slab` | 2 | [`CONCRETE_SLAB()`](../src/block/ColoredSlab.php) | Slab placement and matching half combination. |
| `yellow_concrete_stairs` | 40 | [`CONCRETE_STAIRS()`](../src/block/ColoredStairs.php) | Stair orientation, shape and collision. |
| `yellow_wool_double_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `yellow_wool_slab` | 2 | [`WOOL_SLAB()`](../src/block/WoolSlab.php) | Slab placement and matching half combination. |
| `yellow_wool_stairs` | 40 | [`WOOL_STAIRS()`](../src/block/WoolStairs.php) | Stair orientation, shape and collision. |

## Previously incomplete blocks

| Bedrock name | States fixed | PocketMine factories | Change |
| --- | ---: | --- | --- |
| `brown_mushroom_block` | 2 | [`BROWN_MUSHROOM_BLOCK()`](../src/block/BrownMushroomBlock.php) | Reads remaining cap face combinations. |
| `cauldron` | 6 | [`CAULDRON()`](../src/block/Cauldron.php), [`LAVA_CAULDRON()`](../src/block/LavaCauldron.php), [`POWDER_SNOW_CAULDRON()`](../src/block/PowderSnowCauldron.php), [`WATER_CAULDRON()`](../src/block/WaterCauldron.php) | Reads the remaining fill and liquid combinations. |
| `mushroom_stem` | 14 | [`ALL_SIDED_MUSHROOM_STEM()`](../src/block/MushroomStem.php), [`MUSHROOM_STEM()`](../src/block/MushroomStem.php) | Reads remaining stem face combinations. |
| `red_mushroom_block` | 2 | [`RED_MUSHROOM_BLOCK()`](../src/block/RedMushroomBlock.php) | Reads remaining cap face combinations. |
