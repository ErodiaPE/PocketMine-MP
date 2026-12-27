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

namespace pocketmine\block;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\DripstoneThickness;
use pocketmine\block\utils\DyeColor;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function iterator_count;

class PhysicalBlocksTest extends TestCase{

	/**
	 * @param Block[] $blocks indexed by "x:y:z", anything else is air
	 */
	private function createWorld(array $blocks) : World{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($blocks, $world) : Block{
			$block = clone ($blocks["$x:$y:$z"] ?? VanillaBlocks::AIR());
			$block->position($world, $x, $y, $z);
			return $block;
		});
		return $world;
	}

	public function testStatePermutations() : void{
		foreach([
			[VanillaBlocks::POINTED_DRIPSTONE(), 10],
			[VanillaBlocks::SULFUR_SPIKE(), 10],
			[VanillaBlocks::ICICLE(), 20],
			[VanillaBlocks::SCAFFOLDING(), 32],
			[VanillaBlocks::SUSPICIOUS_SAND(), 8],
			[VanillaBlocks::SUSPICIOUS_GRAVEL(), 8],
			[VanillaBlocks::BRITTLE_ICE(), 4],
			[VanillaBlocks::ICE_CRYSTAL(), 6]
		] as [$block, $count]){
			self::assertSame($count, iterator_count($block->generateStatePermutations()), $block->getName());
		}
	}

	public function testCollisionBoxes() : void{
		$tip = VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true)->getCollisionBoxes()[0];
		self::assertSame(5 / 16, $tip->minY);
		self::assertSame(1.0, (float) $tip->maxY);
		self::assertSame(15 / 16, VanillaBlocks::HONEY_BLOCK()->getCollisionBoxes()[0]->maxY);
		self::assertSame(14 / 16, VanillaBlocks::SCAFFOLDING()->getCollisionBoxes()[0]->minY);
		self::assertCount(0, VanillaBlocks::POWDER_SNOW()->getCollisionBoxes());
	}

	public function testDripstoneThickness() : void{
		$spike = VanillaBlocks::POINTED_DRIPSTONE()->setHanging(true);
		$tip = clone $spike;
		$frustum = (clone $spike)->setThickness(DripstoneThickness::FRUSTUM);

		$world = $this->createWorld(["0:8:0" => $frustum, "0:7:0" => $tip]);
		self::assertSame(DripstoneThickness::TIP, $spike->calculateThickness($world->getBlockAt(0, 7, 0)));
		self::assertSame(DripstoneThickness::FRUSTUM, $spike->calculateThickness($world->getBlockAt(0, 8, 0)));
		self::assertSame(DripstoneThickness::BASE, $spike->calculateThickness($world->getBlockAt(0, 9, 0)));

		$world = $this->createWorld(["0:10:0" => $frustum, "0:8:0" => $frustum]);
		self::assertSame(DripstoneThickness::MIDDLE, $spike->calculateThickness($world->getBlockAt(0, 9, 0)));

		$world = $this->createWorld(["0:6:0" => (clone $tip)->setHanging(false)]);
		self::assertSame(DripstoneThickness::MERGE, $spike->calculateThickness($world->getBlockAt(0, 7, 0)));
	}

	public function testScaffoldingStability() : void{
		$scaffolding = VanillaBlocks::SCAFFOLDING();

		$world = $this->createWorld(["0:0:0" => VanillaBlocks::STONE(), "0:1:0" => $scaffolding]);
		self::assertSame(0, $scaffolding->calculateStability($world->getBlockAt(0, 1, 0)));
		self::assertSame(0, $scaffolding->calculateStability($world->getBlockAt(0, 2, 0)));
		self::assertSame(1, $scaffolding->calculateStability($world->getBlockAt(1, 1, 0)));
		self::assertSame(Scaffolding::MAX_STABILITY, $scaffolding->calculateStability($world->getBlockAt(5, 5, 5)));
	}

	public function testSlabsOnlyCombineWithTheSameMaterialAndColour() : void{
		foreach([VanillaBlocks::WOOL_SLAB(), VanillaBlocks::CONCRETE_SLAB()] as $slab){
			$slab->setColor(DyeColor::RED);
			$top = new Vector3(0.5, 0.5, 0.5);
			self::assertTrue($slab->canBePlacedAt(clone $slab, $top, Facing::UP, true));
			self::assertFalse($slab->canBePlacedAt((clone $slab)->setColor(DyeColor::BLUE), $top, Facing::UP, true));
		}
	}
}
