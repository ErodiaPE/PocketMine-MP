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
use pocketmine\block\utils\CompostChance;
use pocketmine\block\utils\CopperOxidation;
use pocketmine\block\utils\CreakingHeartState;
use pocketmine\item\VanillaItems;
use pocketmine\math\Axis;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\Position;
use pocketmine\world\World;
use function array_unique;

class UtilityBlocksTest extends TestCase{

	public function testStatesAreDistinct() : void{
		$ids = [];
		foreach(CreakingHeartState::cases() as $state){
			foreach([Axis::X, Axis::Y, Axis::Z] as $axis){
				foreach([false, true] as $natural){
					$ids[] = VanillaBlocks::CREAKING_HEART()->setState($state)->setNatural($natural)->setAxis($axis)->getStateId();
				}
			}
		}
		self::assertCount(18, array_unique($ids));

		$ids = [];
		for($level = 0; $level <= Composter::READY_LEVEL; ++$level){
			$ids[] = VanillaBlocks::COMPOSTER()->setFillLevel($level)->getStateId();
		}
		self::assertCount(9, array_unique($ids));
	}

	public function testNeighbouringCopperChangesWeatheringChance() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$position = new Position(0, 64, 0, $world);
		$air = VanillaBlocks::AIR();
		$copper = VanillaBlocks::COPPER_CHEST()->setOxidation(CopperOxidation::EXPOSED);
		$older = VanillaBlocks::COPPER_GOLEM_STATUE()->setOxidation(CopperOxidation::WEATHERED);
		$younger = VanillaBlocks::COPPER()->setWaxed(true);
		$world->method("getBlockAt")->willReturnCallback(static fn(int $x, int $y, int $z) : Block => match([$x, $y, $z]){
			[0, 64, 0], [1, 66, 2] => VanillaBlocks::COPPER(), //centre and distance 5 must be ignored
			[1, 66, 1] => $copper,
			[-2, 63, 0] => $older,
			[0, 63, 0] => $younger,
			default => $air
		});
		self::assertEqualsWithDelta(4 / 9, CopperOxidation::EXPOSED->getWeatheringChance($position), 0.00001);
		self::assertSame(0.75, CopperOxidation::NONE->getWeatheringChance($position));
		self::assertSame(0.0, CopperOxidation::OXIDIZED->getWeatheringChance($position));
		self::assertFalse($younger->ticksRandomly());
		$younger->setWaxed(false);
		self::assertTrue($younger->ticksRandomly());
		self::assertSame(0.0, CopperOxidation::EXPOSED->getWeatheringChance($position));
		self::assertFalse($younger->setOxidation(CopperOxidation::OXIDIZED)->ticksRandomly());
	}

	public function testWaxingCopperDoorUpdatesBothHalves() : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$bottom = VanillaBlocks::COPPER_DOOR();
		$top = (clone $bottom)->setTop(true);
		$bottom->position($world, 1, 2, 3);
		$top->position($world, 1, 3, 3);
		self::assertTrue($bottom->ticksRandomly());
		self::assertFalse($top->ticksRandomly());
		$world->method("getBlockAt")->willReturn($top);
		$world->method("getBlock")->willReturn($top);
		$world->expects(self::exactly(2))->method("setBlock")->with(self::anything(), self::callback(static fn(CopperDoor $block) => $block->isWaxed()));
		$honeycomb = VanillaItems::HONEYCOMB();
		self::assertTrue($bottom->onInteractCopper($honeycomb, Facing::UP, new Vector3(0, 0, 0)));
		self::assertTrue($honeycomb->isNull());
	}

	public function testCompostChance() : void{
		//these items place crop blocks, but must be matched as items
		self::assertSame(30, CompostChance::get(VanillaItems::WHEAT_SEEDS()));
		foreach([VanillaBlocks::CHERRY_SAPLING(), VanillaBlocks::PALE_OAK_SAPLING(), VanillaBlocks::POPLAR_SAPLING(), VanillaBlocks::MANGROVE_PROPAGULE(), VanillaBlocks::LEAF_LITTER(), VanillaBlocks::PALE_MOSS_CARPET()] as $plant){
			self::assertSame(30, CompostChance::get($plant->asItem()), $plant->getName());
		}
		self::assertSame(65, CompostChance::get(VanillaBlocks::MOSS_BLOCK()->asItem()));
		self::assertSame(65, CompostChance::get(VanillaItems::CARROT()));
		self::assertSame(100, CompostChance::get(VanillaBlocks::CAKE()->asItem()));
		self::assertSame(0, CompostChance::get(VanillaItems::BONE_MEAL()));
		self::assertSame(0, CompostChance::get(VanillaItems::AIR()));
	}

	public function testBeeNestNeedsSilkTouch() : void{
		self::assertSame([], VanillaBlocks::BEE_NEST()->getDrops(VanillaItems::AIR()));
		self::assertCount(1, VanillaBlocks::BEEHIVE()->getDrops(VanillaItems::AIR()));
	}
}
