<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\world\generator\object;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\Leaves;
use pocketmine\block\MangrovePropagule;
use pocketmine\block\MushroomStem;
use pocketmine\block\RedMushroomBlock;
use pocketmine\block\Sapling;
use pocketmine\block\utils\CompostChance;
use pocketmine\block\utils\DirtType;
use pocketmine\block\utils\SaplingType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wood;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use pocketmine\world\World;
use function array_map;
use function array_slice;
use function array_values;
use function krsort;
use function mt_srand;

final class TreeGenerationTest extends TestCase{
	/** @var array<int, array<int, array<int, Block>>> */
	private array $blocks = [];

	private function interactiveWorld(?Block $ground = null) : World{
		$this->blocks = [];
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$at = function(int $x, int $y, int $z) use ($ground) : Block{
			return $this->blocks[$x][$y][$z] ?? ($y < 64 ? ($ground ?? VanillaBlocks::DIRT()) : VanillaBlocks::AIR());
		};
		$world->method("getBlock")->willReturnCallback(fn(Vector3 $pos) => $at($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		$world->method("getBlockAt")->willReturnCallback($at);
		$world->method("setBlock")->willReturnCallback(function(Vector3 $pos, Block $block) use ($world) : void{
			$this->plant($world, $pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $block);
		});
		$world->method("setBlockAt")->willReturnCallback(function(int $x, int $y, int $z, Block $block) use ($world) : void{
			$this->plant($world, $x, $y, $z, $block);
		});
		return $world;
	}

	private function plant(World $world, int $x, int $y, int $z, Block $block) : void{
		$block = clone $block;
		$block->position($world, $x, $y, $z);
		$this->blocks[$x][$y][$z] = $block;
	}

	/** Flat dirt world, with an optional stone ceiling */
	private function world(?int $ceiling = null) : ChunkManager{
		$world = self::createStub(ChunkManager::class);
		$world->method("getBlockAt")->willReturnCallback(fn(int $x, int $y, int $z) : Block => match(true){
			$y < 64 => VanillaBlocks::DIRT(),
			$y === $ceiling => VanillaBlocks::STONE(),
			default => VanillaBlocks::AIR()
		});
		$world->method("isInWorld")->willReturn(true);
		return $world;
	}

	public function testEverySaplingGrowsATreeUnlessObstructed() : void{
		foreach(SaplingType::cases() as $type){
			for($seed = 0; $seed < 20; ++$seed){
				$random = new Random($seed);
				$tree = TreeFactory::get($random, $type->getTreeType());
				self::assertNotNull($tree->getBlockTransaction($this->world(), 0, 64, 0, $random), $type->name);
				self::assertNull($tree->getBlockTransaction($this->world(66), 0, 64, 0, $random), $type->name);
			}
		}
	}

	public function testLargeTreesHaveATwoByTwoTrunk() : void{
		foreach([TreeType::SPRUCE, TreeType::JUNGLE, TreeType::DARK_OAK, TreeType::PALE_OAK] as $type){
			$random = new Random(1);
			$transaction = TreeFactory::get($random, $type, true)->getBlockTransaction($this->world(), 0, 64, 0, $random);
			self::assertNotNull($transaction);
			foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
				self::assertInstanceOf(Wood::class, $transaction->fetchBlockAt($x, 64, $z), $type->name);
			}
		}
	}

	public function testMangroveStandsOnRoots() : void{
		$random = new Random(1);
		$transaction = TreeFactory::get($random, TreeType::MANGROVE)->getBlockTransaction($this->world(), 0, 64, 0, $random);
		self::assertNotNull($transaction);
		self::assertTrue($transaction->fetchBlockAt(0, 64, 0)->isSameState(VanillaBlocks::AIR()));
		self::assertTrue($transaction->fetchBlockAt(0, 63, 0)->isSameState(VanillaBlocks::DIRT()));
		self::assertGreaterThan(30, $this->countType($transaction, BlockTypeIds::MANGROVE_ROOTS));
	}

	public function testMangroveRootsCanReachMudThroughWaterAndRequireNearbyGround() : void{
		$world = self::createStub(ChunkManager::class);
		$world->method("getBlockAt")->willReturnCallback(fn(int $x, int $y, int $z) : Block => match(true){
			$y < 64 => VanillaBlocks::MUD(),
			$y <= 66 => VanillaBlocks::WATER(),
			default => VanillaBlocks::AIR(),
		});
		$world->method("isInWorld")->willReturn(true);
		$tree = new MangroveTree();
		$transaction = $tree->getBlockTransaction($world, 0, 64, 0, new Random(0));
		self::assertNotNull($transaction);
		self::assertGreaterThan(0, $this->countType($transaction, BlockTypeIds::MUDDY_MANGROVE_ROOTS));

		$isolated = self::createStub(ChunkManager::class);
		$isolated->method("getBlockAt")->willReturnCallback(fn(int $x, int $y, int $z) : Block => $x === 0 && $y === 63 && $z === 0 ? VanillaBlocks::DIRT() : VanillaBlocks::AIR());
		$isolated->method("isInWorld")->willReturn(true);
		self::assertNull($tree->getBlockTransaction($isolated, 0, 64, 0, new Random(0)));
	}

	private function countType(BlockTransaction $transaction, int $typeId) : int{
		$count = 0;
		foreach($transaction->getBlocks() as [, , , $block]){
			if($block->getTypeId() === $typeId){
				++$count;
			}
		}
		return $count;
	}

	public function testSaplingsUseBoneMealAndAdvanceBeforeGrowing() : void{
		foreach([
			[VanillaBlocks::OAK_SAPLING(), BlockTypeIds::OAK_LOG],
			[VanillaBlocks::SPRUCE_SAPLING(), BlockTypeIds::SPRUCE_LOG],
			[VanillaBlocks::BIRCH_SAPLING(), BlockTypeIds::BIRCH_LOG],
			[VanillaBlocks::JUNGLE_SAPLING(), BlockTypeIds::JUNGLE_LOG],
			[VanillaBlocks::ACACIA_SAPLING(), BlockTypeIds::ACACIA_LOG],
			[VanillaBlocks::CHERRY_SAPLING(), BlockTypeIds::CHERRY_LOG],
			[VanillaBlocks::POPLAR_SAPLING(), BlockTypeIds::POPLAR_LOG],
		] as [$sapling, $logId]){
			$world = $this->interactiveWorld(VanillaBlocks::MOSS_BLOCK());
			$this->plant($world, 0, 64, 0, $sapling);
			$meal = VanillaItems::BONE_MEAL();
			mt_srand(1); // The first fertilizer roll is 46, so the meal is consumed without advancing.
			self::assertTrue($world->getBlockAt(0, 64, 0)->onInteract($meal, Facing::UP, Vector3::zero()));
			self::assertTrue($meal->isNull());
			$unready = $world->getBlockAt(0, 64, 0);
			self::assertInstanceOf(Sapling::class, $unready);
			self::assertFalse($unready->isReady());
			mt_srand(0); // The first fertilizer roll is 45, so the sapling advances.
			self::assertTrue($world->getBlockAt(0, 64, 0)->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
			$ready = $world->getBlockAt(0, 64, 0);
			self::assertInstanceOf(Sapling::class, $ready);
			self::assertTrue($ready->isReady());
			mt_srand(0);
			self::assertTrue($ready->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
			self::assertSame($logId, $world->getBlockAt(0, 64, 0)->getTypeId());
		}
	}

	public function testAzaleasBambooAndPropagulesUseBoneMeal() : void{
		foreach([VanillaBlocks::AZALEA(), VanillaBlocks::FLOWERING_AZALEA(), VanillaBlocks::BAMBOO_SAPLING(), VanillaBlocks::MANGROVE_PROPAGULE()] as $plant){
			$world = $this->interactiveWorld();
			$this->plant($world, 0, 64, 0, $plant);
			$this->plant($world, 0, 65, 0, VanillaBlocks::STONE());
			$meal = VanillaItems::BONE_MEAL();
			mt_srand(0);
			self::assertFalse($world->getBlockAt(0, 64, 0)->onInteract($meal, Facing::UP, Vector3::zero()));
			self::assertSame(1, $meal->getCount());
			$this->plant($world, 0, 65, 0, VanillaBlocks::AIR());
			mt_srand(0);
			self::assertTrue($world->getBlockAt(0, 64, 0)->onInteract($meal, Facing::UP, Vector3::zero()));
			self::assertTrue($meal->isNull());
			switch($plant->getTypeId()){
				case BlockTypeIds::BAMBOO_SAPLING:
					self::assertSame(BlockTypeIds::BAMBOO, $world->getBlockAt(0, 64, 0)->getTypeId());
					self::assertSame(BlockTypeIds::BAMBOO, $world->getBlockAt(0, 65, 0)->getTypeId());
					break;
				case BlockTypeIds::MANGROVE_PROPAGULE:
					self::assertSame(BlockTypeIds::AIR, $world->getBlockAt(0, 64, 0)->getTypeId());
					self::assertContains(BlockTypeIds::MANGROVE_ROOTS, array_map(
						fn(int $y) => $world->getBlockAt(0, $y, 0)->getTypeId(),
						[68, 69, 70]
					));
					break;
				default:
					self::assertSame(BlockTypeIds::OAK_LOG, $world->getBlockAt(0, 64, 0)->getTypeId());
					self::assertTrue($world->getBlockAt(0, 63, 0)->isSameState(VanillaBlocks::DIRT()->setDirtType(DirtType::ROOTED)));
			}
		}
	}

	public function testBambooBoneMealDoesNotReplaceTheSecondBlockAboveIt() : void{
		$world = $this->interactiveWorld(VanillaBlocks::MOSS_BLOCK());
		$this->plant($world, 0, 64, 0, VanillaBlocks::BAMBOO());
		$this->plant($world, 0, 66, 0, VanillaBlocks::STONE());
		mt_srand(1); // mt_rand(1, 2) requests two stems.
		self::assertTrue($world->getBlockAt(0, 64, 0)->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
		self::assertSame(BlockTypeIds::BAMBOO, $world->getBlockAt(0, 65, 0)->getTypeId());
		self::assertSame(BlockTypeIds::STONE, $world->getBlockAt(0, 66, 0)->getTypeId());
	}

	public function testTwoByTwoGrowthCannotReplaceAnExistingLogOrUseStoneAsSoil() : void{
		foreach([VanillaBlocks::SPRUCE_SAPLING(), VanillaBlocks::JUNGLE_SAPLING()] as $sapling){
			foreach([true, false] as $blocked){
				$world = $this->interactiveWorld();
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
					$this->plant($world, $x, 64, $z, (clone $sapling)->setReady(true));
				}
				if($blocked){
					$this->plant($world, 1, 65, 1, VanillaBlocks::JUNGLE_LOG());
				}
				mt_srand(0);
				self::assertTrue($world->getBlockAt(1, 64, 1)->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
					self::assertInstanceOf($blocked ? Sapling::class : Wood::class, $world->getBlockAt($x, 64, $z));
				}
			}
		}
		$world = $this->interactiveWorld();
		$this->plant($world, 1, 63, 1, VanillaBlocks::STONE());
		self::assertNull((new MegaJungleTree())->getBlockTransaction($world, 0, 64, 0, new Random(0)));
	}

	public function testCanopiesCaptureSpeciesSpecificFeatures() : void{
		$world = $this->world();
		foreach([
			[new CherryTree(), 110, 410],
			[new PoplarTree(VanillaBlocks::RED_POPLAR_LEAVES()), 140, 320],
			[new DarkOakTree(VanillaBlocks::DARK_OAK_LOG(), VanillaBlocks::DARK_OAK_LEAVES()), 95, 155],
			[new AzaleaTree(), 40, 90],
			[new MangroveTree(), 100, 475],
			[new MegaJungleTree(), 180, 400],
		] as [$tree, $minLeaves, $maxLeaves]){
			$transaction = $tree->getBlockTransaction($world, 0, 64, 0, new Random(0));
			self::assertNotNull($transaction);
			$leaves = 0;
			$lateralLogs = 0;
			foreach($transaction->getBlocks() as [$x, , $z, $block]){
				$leaves += (int) ($block instanceof Leaves);
				$lateralLogs += (int) ($block instanceof Wood && ($x < 0 || $x >= 2 || $z < 0 || $z >= 2));
			}
			self::assertGreaterThanOrEqual($minLeaves, $leaves, $tree::class);
			self::assertLessThanOrEqual($maxLeaves, $leaves, $tree::class);
			self::assertGreaterThan(0, $lateralLogs, $tree::class);
		}
		$megaPine = (new MegaSpruceTree(pine: true))->getBlockTransaction($world, 0, 64, 0, new Random(0));
		$megaSpruce = (new MegaSpruceTree())->getBlockTransaction($world, 0, 64, 0, new Random(0));
		self::assertNotNull($megaPine);
		self::assertNotNull($megaSpruce);
		self::assertSame(BlockTypeIds::PODZOL, $megaPine->fetchBlockAt(0, 63, 0)->getTypeId());
		self::assertSame(BlockTypeIds::PODZOL, $megaSpruce->fetchBlockAt(1, 63, 1)->getTypeId());
		self::assertNotSame($this->countType($megaPine, BlockTypeIds::SPRUCE_LEAVES), $this->countType($megaSpruce, BlockTypeIds::SPRUCE_LEAVES));
	}

	public function testGiantTreesTaperToASingleLogBelowTheirCrown() : void{
		foreach([TreeType::JUNGLE, TreeType::SPRUCE] as $type){
			for($seed = 0; $seed < 5; ++$seed){
				$random = new Random($seed);
				$tree = TreeFactory::get($random, $type, large: true, fromSapling: true);
				$tx = $tree->getBlockTransaction($this->world(), -21, 64, -17, $random);
				self::assertNotNull($tx);
				$leaves = $logs = [];
				foreach($tx->getBlocks() as [, $y, , $block]){
					$leaves[$y] = ($leaves[$y] ?? 0) + (int) ($block instanceof Leaves);
					$logs[$y] = ($logs[$y] ?? 0) + (int) ($block instanceof Wood);
				}
				krsort($leaves);
				krsort($logs);
				self::assertSame([0, 1, 4], array_slice($logs, 0, 3));
				if($type === TreeType::JUNGLE){
					self::assertSame([44, 67, 100], array_slice($leaves, 0, 3));
				}else{
					self::assertSame(4, array_values($leaves)[0]);
					self::assertContains(array_values($leaves)[1], [3, 11]);
					self::assertContains(64, $leaves);
				}
			}
		}
	}

	public function testRoofedOaksFinishWithACrossAndOptionalCap() : void{
		foreach([TreeType::DARK_OAK, TreeType::PALE_OAK] as $type){
			for($seed = 0; $seed < 4; ++$seed){
				$random = new Random($seed);
				$tx = TreeFactory::get($random, $type, true, true)->getBlockTransaction($this->world(), 0, 64, 0, $random);
				self::assertNotNull($tx);
				$layers = [];
				foreach($tx->getBlocks() as [, $y, , $block]){
					if($block instanceof Leaves){
						$layers[$y] = ($layers[$y] ?? 0) + 1;
					}
				}
				krsort($layers);
				$profile = array_values($layers);
				$cross = $profile[0] === 4 ? 1 : 0;
				self::assertSame(24, $profile[$cross]);
				self::assertGreaterThanOrEqual(51, $profile[$cross + 1]);
			}
		}
	}

	public function testMangroveRootHeightAndHangingPropaguleSpacing() : void{
		foreach([false, true] as $tall){
			$tx = (new MangroveTree($tall))->getBlockTransaction($this->world(), 0, 64, 0, new Random(0));
			self::assertNotNull($tx);
			$base = 64;
			while($base < 72 && !$tx->fetchBlockAt(0, $base, 0) instanceof Wood){
				++$base;
			}
			self::assertGreaterThanOrEqual($tall ? 69 : 65, $base);
			self::assertLessThanOrEqual($tall ? 71 : 67, $base);
			self::assertSame(BlockTypeIds::MANGROVE_ROOTS, $tx->fetchBlockAt(0, $base - 1, 0)->getTypeId());
			$seen = [];
			foreach($tx->getBlocks() as [$x, $y, $z, $block]){
				if(!$block instanceof MangrovePropagule){
					continue;
				}
				self::assertTrue($block->isHanging());
				self::assertSame(BlockTypeIds::MANGROVE_LEAVES, $tx->fetchBlockAt($x, $y + 1, $z)->getTypeId());
				self::assertFalse(isset($seen[$x][$y][$z]));
				for($dx = -1; $dx <= 1; ++$dx){
					for($dz = -1; $dz <= 1; ++$dz){
						$seen[$x + $dx][$y][$z + $dz] = true;
					}
				}
			}
			self::assertNotEmpty($seen);
		}
	}

	public function testFlowerNearSaplingCanProduceASouthFacingNest() : void{
		foreach([[VanillaBlocks::OAK_SAPLING(), 24], [VanillaBlocks::BIRCH_SAPLING(), 38]] as [$sapling, $seed]){
			foreach([2, 3] as $distance){
				$world = $this->interactiveWorld();
				$this->plant($world, 0, 64, 0, $sapling->setReady(true));
				$this->plant($world, $distance, 64, 0, VanillaBlocks::DANDELION());
				mt_srand($seed);
				self::assertTrue($world->getBlockAt(0, 64, 0)->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
				$nests = 0;
				for($y = 65; $y <= 70; ++$y){
					$block = $world->getBlockAt(0, $y, 1);
					if($block instanceof \pocketmine\block\BeeNest){
						++$nests;
						self::assertSame(Facing::SOUTH, $block->getFacing());
						self::assertInstanceOf(Leaves::class, $world->getBlockAt(0, $y + 1, 1));
					}
				}
				self::assertSame($distance === 2 ? 1 : 0, $nests);
			}
		}
	}

	public function testPropaguleStageIsBounded() : void{
		self::assertSame(4, VanillaBlocks::MANGROVE_PROPAGULE()->setStage(4)->getStage());
		$this->expectException(\InvalidArgumentException::class);
		VanillaBlocks::MANGROVE_PROPAGULE()->setStage(5);
	}

	public function testDarkAndPaleOakRequireMatchingSquareFromAnyCorner() : void{
		foreach([VanillaBlocks::DARK_OAK_SAPLING(), VanillaBlocks::PALE_OAK_SAPLING()] as $type){
			foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
				$world = $this->interactiveWorld();
				$this->plant($world, $x, 64, $z, $type);
				$sapling = $world->getBlockAt($x, 64, $z);
				$meal = VanillaItems::BONE_MEAL();
				self::assertFalse($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				self::assertSame(1, $meal->getCount());
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$sx, $sz]){
					$this->blocks[$sx][64][$sz] = clone $type;
				}
				$this->blocks[1 - $x][64][1 - $z] = VanillaBlocks::OAK_SAPLING();
				self::assertFalse($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				$this->plant($world, 1 - $x, 64, 1 - $z, $type);
				mt_srand(0);
				self::assertTrue($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				self::assertTrue($meal->isNull());
				$ready = $world->getBlockAt($x, 64, $z);
				self::assertInstanceOf(Sapling::class, $ready);
				self::assertTrue($ready->isReady());
				mt_srand(0);
				self::assertTrue($ready->onInteract(VanillaItems::BONE_MEAL(), Facing::UP, Vector3::zero()));
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$sx, $sz]){
					self::assertInstanceOf(Wood::class, $world->getBlockAt($sx, 64, $sz));
				}
			}
		}
	}

	public function testOnlyMatureHangingPropagulesDropAnItem() : void{
		$plant = VanillaBlocks::MANGROVE_PROPAGULE()->setHanging(true);
		$hand = VanillaItems::AIR();
		for($stage = 0; $stage < MangrovePropagule::MAX_STAGE; ++$stage){
			self::assertSame([], $plant->setStage($stage)->getDrops($hand));
		}
		$drops = $plant->setStage(MangrovePropagule::MAX_STAGE)->getDrops($hand);
		self::assertCount(1, $drops);
		self::assertTrue($drops[0]->equalsExact(VanillaBlocks::MANGROVE_PROPAGULE()->asItem()));
		self::assertTrue(VanillaBlocks::FLOWER_POT()->canAddPlant(VanillaBlocks::MANGROVE_PROPAGULE()));
	}

	public function testBigOakTreeGeneratesBranchesAndRespectsObstruction() : void{
		$sawBig = false;
		$sawSmall = false;
		for($seed = 0; $seed < 50; ++$seed){
			$random = new Random($seed);
			$tree = TreeFactory::get($random, TreeType::OAK);
			if($tree instanceof BigOakTree){
				$sawBig = true;
			}else{
				$sawSmall = true;
			}
		}
		self::assertTrue($sawBig);
		self::assertTrue($sawSmall);

		$big = new BigOakTree();
		$tx = $big->getBlockTransaction($this->world(), 0, 64, 0, new Random(4));
		self::assertNotNull($tx);
		$sideLogs = 0;
		foreach($tx->getBlocks() as [$x, $y, $z, $block]){
			if($block instanceof Wood && ($x !== 0 || $z !== 0)){
				++$sideLogs;
			}
		}
		self::assertGreaterThan(0, $sideLogs);
		self::assertNull($big->getBlockTransaction($this->world(66), 0, 64, 0, new Random(4)));
	}

	public function testHugeMushroomsGrowWithBoneMealAndRejectStoneOrObstruction() : void{
		foreach([
			[VanillaBlocks::RED_MUSHROOM(), BlockTypeIds::RED_MUSHROOM_BLOCK],
			[VanillaBlocks::BROWN_MUSHROOM(), BlockTypeIds::BROWN_MUSHROOM_BLOCK],
		] as [$template, $expectedCapId]){
			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$world->method("isInWorld")->willReturn(true);
			$this->blocks = [];
			$at = function(int $x, int $y, int $z) : Block{
				return $this->blocks[$x][$y][$z] ?? ($y < 64 ? VanillaBlocks::MYCELIUM() : VanillaBlocks::AIR());
			};
			$world->method("getBlock")->willReturnCallback(fn(Vector3 $pos) => $at($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
			$world->method("getBlockAt")->willReturnCallback($at);
			$world->method("setBlockAt")->willReturnCallback(function(int $x, int $y, int $z, Block $block) : void{
				$this->blocks[$x][$y][$z] = $block;
			});

			$mushroom = clone $template;
			$mushroom->position($world, 0, 64, 0);
			$this->blocks[0][64][0] = $mushroom;
			$meal = VanillaItems::BONE_MEAL();
			self::assertTrue($mushroom->onInteract($meal, Facing::UP, Vector3::zero()));
			self::assertTrue($meal->isNull());
			self::assertInstanceOf(MushroomStem::class, $at(0, 64, 0));

			$capCount = 0;
			foreach($this->blocks as $col){
				foreach($col as $layer){
					foreach($layer as $block){
						if($block instanceof RedMushroomBlock && $block->getTypeId() === $expectedCapId){
							++$capCount;
						}
					}
				}
			}
			self::assertGreaterThan(0, $capCount);
		}

		$stoneWorld = self::createStub(ChunkManager::class);
		$stoneWorld->method("isInWorld")->willReturn(true);
		$stoneWorld->method("getBlockAt")->willReturnCallback(fn(int $x, int $y, int $z) : Block => $y < 64 ? VanillaBlocks::STONE() : VanillaBlocks::AIR());
		$hugeRed = new HugeMushroom(VanillaBlocks::RED_MUSHROOM_BLOCK(), red: true);
		self::assertNull($hugeRed->getBlockTransaction($stoneWorld, 0, 64, 0, new Random(1)));
		self::assertNull($hugeRed->getBlockTransaction($this->world(66), 0, 64, 0, new Random(1)));
	}

	public function testAzaleaFuelAndNetherFungusComposting() : void{
		self::assertSame(100, VanillaBlocks::AZALEA()->getFuelTime());
		self::assertSame(100, VanillaBlocks::FLOWERING_AZALEA()->getFuelTime());
		self::assertSame(65, CompostChance::get(VanillaBlocks::CRIMSON_FUNGUS()->asItem()));
		self::assertSame(65, CompostChance::get(VanillaBlocks::WARPED_FUNGUS()->asItem()));
	}
}
