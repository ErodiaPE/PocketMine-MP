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
use pocketmine\block\MangrovePropagule;
use pocketmine\block\utils\SaplingType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Wood;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;
use pocketmine\world\ChunkManager;
use pocketmine\world\World;

final class TreeGenerationTest extends TestCase{
	/** @var array<int, array<int, array<int, Block>>> */
	private array $blocks = [];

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
		self::assertTrue($transaction->fetchBlockAt(0, 64, 0)->isSameState(VanillaBlocks::MANGROVE_ROOTS()));
		self::assertTrue($transaction->fetchBlockAt(0, 63, 0)->isSameState(VanillaBlocks::DIRT()));
	}

	public function testPropaguleStageIsBounded() : void{
		self::assertSame(4, VanillaBlocks::MANGROVE_PROPAGULE()->setStage(4)->getStage());
		$this->expectException(\InvalidArgumentException::class);
		VanillaBlocks::MANGROVE_PROPAGULE()->setStage(5);
	}

	public function testDarkAndPaleOakRequireMatchingSquareFromAnyCorner() : void{
		foreach([VanillaBlocks::DARK_OAK_SAPLING(), VanillaBlocks::PALE_OAK_SAPLING()] as $type){
			foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $z]){
				$world = self::createStub(World::class);
				$world->method("isLoaded")->willReturn(true);
				$world->method("isInWorld")->willReturn(true);
				$this->blocks = [];
				$at = function(int $x, int $y, int $z) : Block{
					return $this->blocks[$x][$y][$z] ?? ($y < 64 ? VanillaBlocks::DIRT() : VanillaBlocks::AIR());
				};
				$world->method("getBlock")->willReturnCallback(fn(Vector3 $pos) => $at($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
				$world->method("getBlockAt")->willReturnCallback($at);
				$world->method("setBlockAt")->willReturnCallback(function(int $x, int $y, int $z, Block $block) : void{
					$this->blocks[$x][$y][$z] = $block;
				});
				$sapling = clone $type;
				$sapling->position($world, $x, 64, $z);
				$meal = VanillaItems::BONE_MEAL();
				$this->blocks[$x][64][$z] = $sapling;
				self::assertFalse($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				self::assertSame(1, $meal->getCount());
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$sx, $sz]){
					$this->blocks[$sx][64][$sz] = clone $type;
				}
				$this->blocks[1 - $x][64][1 - $z] = VanillaBlocks::OAK_SAPLING();
				self::assertFalse($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				$this->blocks[1 - $x][64][1 - $z] = clone $type;
				self::assertTrue($sapling->onInteract($meal, Facing::UP, Vector3::zero()));
				self::assertTrue($meal->isNull());
				foreach([[0, 0], [1, 0], [0, 1], [1, 1]] as [$sx, $sz]){
					self::assertInstanceOf(Wood::class, $at($sx, 64, $sz));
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
}
