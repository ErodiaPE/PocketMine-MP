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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\block\inventory\CrafterInventory;
use pocketmine\block\tile\Barrel;
use pocketmine\block\utils\LeverFacing;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\RedstoneWireConnectionType;
use pocketmine\block\utils\SculkSensorPhase;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\timings\Timings;
use pocketmine\world\Position;
use pocketmine\world\World;

final class RedstonePowerTest extends TestCase{

	/** @var array<string, Block> */
	private array $blocks = [];
	private World&MockObject $world;

	protected function setUp() : void{
		$this->world = self::createMock(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("getBlockAt")->willReturnCallback($this->getBlock(...));
		$this->world->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			$this->putBlock($block, $position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		});
	}

	private function putBlock(Block $block, int $x, int $y, int $z) : void{
		$block = clone $block;
		$block->position($this->world, $x, $y, $z);
		$this->blocks["$x:$y:$z"] = $block;
	}

	private function getBlock(int $x, int $y, int $z) : Block{
		if(isset($this->blocks["$x:$y:$z"])){
			return clone $this->blocks["$x:$y:$z"];
		}
		$air = VanillaBlocks::AIR();
		$air->position($this->world, $x, $y, $z);
		return $air;
	}

	public function testLeverStronglyPowersOnlyItsSupportAndPowerConductsAtMostOneBlock() : void{
		$lever = VanillaBlocks::LEVER()->setFacing(LeverFacing::EAST)->setActivated(true);
		foreach(Facing::ALL as $face){
			self::assertSame(15, RedstonePower::getOutput($lever, $face));
			self::assertSame($face === Facing::WEST ? 15 : 0, RedstonePower::getOutput($lever, $face, true));
		}

		$this->putBlock($lever, 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), -1, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), -2, 64, 0);
		self::assertSame(15, RedstonePower::getInputFrom($this->getBlock(-2, 64, 0), Facing::EAST));
		self::assertSame(0, RedstonePower::getInputFrom($this->getBlock(-3, 64, 0), Facing::EAST));
		self::assertSame(0, RedstonePower::getInput($this->getBlock(-2, 64, 0), Facing::EAST));

		$this->putBlock(VanillaBlocks::GLASS(), -1, 64, 0);
		self::assertSame(0, RedstonePower::getInputFrom($this->getBlock(-2, 64, 0), Facing::EAST));
		$lever->setFacing(LeverFacing::UP_AXIS_X);
		self::assertSame(15, RedstonePower::getOutput($lever, Facing::DOWN, true));
		self::assertSame(0, RedstonePower::getOutput($lever, Facing::UP, true));
		self::assertSame(0, RedstonePower::getOutput($lever->setActivated(false), Facing::DOWN, true));
	}

	public function testWireDoesNotFeedItselfAndLosesOneLevelPerStep() : void{
		$wire = VanillaBlocks::REDSTONE_WIRE()
			->setConnection(Facing::EAST, RedstoneWireConnectionType::SIDE)
			->setOutputSignalStrength(12);
		$this->putBlock($wire, 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 63, 0);
		self::assertSame(12, RedstonePower::getOutput($wire, Facing::DOWN));
		self::assertSame(12, RedstonePower::getOutput($wire, Facing::EAST));
		self::assertSame(0, RedstonePower::getOutput($wire, Facing::WEST));
		self::assertSame(0, RedstonePower::getOutput($wire, Facing::UP));
		self::assertSame(12, RedstonePower::getConductedPower($this->getBlock(0, 63, 0)));
		self::assertSame(0, RedstonePower::getInput($this->getBlock(0, 64, 0)));

		$this->refreshWireAndAssertStrength(0);
		$this->putBlock(VanillaBlocks::REDSTONE_WIRE()->setOutputSignalStrength(9), 1, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), -1, 64, 0);
		$this->putBlock(VanillaBlocks::REDSTONE_WIRE()->setOutputSignalStrength(7), -1, 65, 0);
		$this->putBlock(VanillaBlocks::TARGET()->setOutputSignalStrength(7), -2, 65, 0);
		$this->refreshWireAndAssertStrength(8);
		$center = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneWire::class, $center);
		self::assertSame(RedstoneWireConnectionType::SIDE, $center->getConnection(Facing::EAST));
		self::assertSame(RedstoneWireConnectionType::UP, $center->getConnection(Facing::WEST));

		$this->putBlock(VanillaBlocks::AIR(), 1, 64, 0);
		$this->refreshWireAndAssertStrength(6);
		$this->putBlock(VanillaBlocks::STONE(), 0, 65, 0);
		$this->refreshWireAndAssertStrength(0);
	}

	private function refreshWireAndAssertStrength(int $expected) : void{
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$wire = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneWire::class, $wire);
		self::assertSame($expected, $wire->getOutputSignalStrength());
	}

	public function testRepeaterReadsItsFacingAndKeepsItsOutputWhenLocked() : void{
		$repeater = VanillaBlocks::REDSTONE_REPEATER()->setFacing(Facing::NORTH)->setDelay(3);
		$this->putBlock($repeater, 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 0, 63, 0);
		$this->putBlock(VanillaBlocks::REDSTONE(), 0, 64, 1);
		$this->putBlock(VanillaBlocks::REDSTONE(), 1, 64, 0);

		$delays = new \SplQueue();
		$this->world->expects(self::exactly(2))->method("scheduleDelayedBlockUpdate")->willReturnCallback(
			static function(Vector3 $position, int $delay) use ($delays) : void{
				self::assertTrue($position->equals(new Vector3(0, 64, 0)));
				$delays->enqueue($delay);
			}
		);

		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		self::assertCount(0, $delays);

		$this->putBlock(VanillaBlocks::TARGET()->setOutputSignalStrength(3), 0, 64, -1);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		self::assertSame(6, $delays->dequeue());
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		$active = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneRepeater::class, $active);
		self::assertTrue($active->isPowered());
		self::assertFalse($active->isLocked());
		foreach(Facing::ALL as $face){
			$expected = $face === Facing::SOUTH ? 15 : 0;
			self::assertSame($expected, RedstonePower::getOutput($active, $face));
			self::assertSame($expected, RedstonePower::getOutput($active, $face, true));
		}

		$lockingComparator = VanillaBlocks::REDSTONE_COMPARATOR()->setFacing(Facing::EAST)->setPowered(true)->setOutputSignalStrength(9);
		$this->putBlock($lockingComparator, 1, 64, 0);
		$this->putBlock(VanillaBlocks::AIR(), 0, 64, -1);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		$locked = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneRepeater::class, $locked);
		self::assertTrue($locked->isLocked());
		self::assertTrue($locked->isPowered());
		self::assertCount(0, $delays);

		$this->putBlock($lockingComparator->setFacing(Facing::WEST), 1, 64, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		$off = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneRepeater::class, $off);
		self::assertFalse($off->isLocked());
		self::assertFalse($off->isPowered());
		self::assertSame(0, RedstonePower::getOutput($off, Facing::SOUTH));
		self::assertSame(6, $delays->dequeue());
		self::assertCount(0, $delays);
	}

	public function testWallTorchInvertsItsSupportAndOnlyStronglyPowersAbove() : void{
		$torch = VanillaBlocks::REDSTONE_TORCH()->setFacing(Facing::WEST);
		foreach(Facing::ALL as $face){
			self::assertSame($face === Facing::EAST ? 0 : 15, RedstonePower::getOutput($torch, $face));
			self::assertSame($face === Facing::UP ? 15 : 0, RedstonePower::getOutput($torch, $face, true));
		}
		$this->putBlock($torch, 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 1, 64, 0);
		$this->putBlock(VanillaBlocks::LEVER()->setFacing(LeverFacing::EAST)->setActivated(true), 2, 64, 0);
		$this->world->expects(self::exactly(2))->method("scheduleDelayedBlockUpdate")->with(
			self::callback(static fn(Vector3 $position) : bool => $position->equals(new Vector3(0, 64, 0))),
			2
		);

		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		self::assertSame(15, RedstonePower::getOutput($this->getBlock(0, 64, 0), Facing::WEST));
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		self::assertSame(0, RedstonePower::getOutput($this->getBlock(0, 64, 0), Facing::WEST));

		$this->putBlock(VanillaBlocks::AIR(), 2, 64, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		self::assertSame(15, RedstonePower::getOutput($this->getBlock(0, 64, 0), Facing::WEST));

		$this->putBlock(VanillaBlocks::LEVER()->setFacing(LeverFacing::WEST)->setActivated(true), 2, 64, 0);
		$this->getBlock(0, 64, 0)->onNearbyBlockChange();
		self::assertSame(15, RedstonePower::getOutput($this->getBlock(0, 64, 0), Facing::WEST));
	}

	public function testComparatorReadsBehindItInBothModes() : void{
		$comparator = VanillaBlocks::REDSTONE_COMPARATOR()->setFacing(Facing::EAST);
		$this->putBlock($comparator, 0, 64, 0);
		$this->putBlock(VanillaBlocks::TARGET()->setOutputSignalStrength(9), 1, 64, 0);
		$this->putBlock(VanillaBlocks::REDSTONE(), -1, 64, 0);
		$side = VanillaBlocks::REDSTONE_WIRE()
			->setOutputSignalStrength(4)
			->setConnection(Facing::SOUTH, RedstoneWireConnectionType::SIDE);
		$this->putBlock($side, 0, 64, -1);

		$this->refreshComparatorAndAssertStrength(9);
		$this->putBlock($comparator->setSubtractMode(true), 0, 64, 0);
		$this->refreshComparatorAndAssertStrength(5);
		$this->putBlock($side->setOutputSignalStrength(10), 0, 64, -1);
		$this->refreshComparatorAndAssertStrength(0);
		$this->putBlock($comparator->setSubtractMode(false), 0, 64, 0);
		$this->refreshComparatorAndAssertStrength(0);
		$this->putBlock($side->setOutputSignalStrength(9), 0, 64, -1);
		$this->refreshComparatorAndAssertStrength(9);
	}

	private function refreshComparatorAndAssertStrength(int $expected) : void{
		$this->getBlock(0, 64, 0)->onScheduledUpdate();
		$output = $this->getBlock(0, 64, 0);
		self::assertInstanceOf(RedstoneComparator::class, $output);
		self::assertSame($expected, $output->getOutputSignalStrength());
		self::assertSame($expected !== 0, $output->isPowered());
		foreach(Facing::ALL as $face){
			$strength = $face === Facing::WEST ? $expected : 0;
			self::assertSame($strength, RedstonePower::getOutput($output, $face));
			self::assertSame($strength, RedstonePower::getOutput($output, $face, true));
		}
	}

	public function testComparatorCanReadAContainerThroughOneSolidBlock() : void{
		Timings::init();
		$barrel = new Barrel($this->world, new Vector3(2, 64, 0));
		$barrel->getInventory()->setItem(0, VanillaItems::APPLE());
		$this->world->method("isInLoadedTerrain")->willReturn(true);
		$this->world->method("getTile")->willReturnCallback(static fn(Vector3 $pos) : ?Barrel => $pos->equals($barrel->getPosition()) ? $barrel : null);
		$this->putBlock(VanillaBlocks::REDSTONE_COMPARATOR()->setFacing(Facing::EAST), 0, 64, 0);
		$this->putBlock(VanillaBlocks::STONE(), 1, 64, 0);
		$this->putBlock(VanillaBlocks::BARREL(), 2, 64, 0);
		$this->refreshComparatorAndAssertStrength(1);
		$this->putBlock(VanillaBlocks::GLASS(), 1, 64, 0);
		$this->refreshComparatorAndAssertStrength(0);
	}

	public function testComparatorContainerSignalsUseStackCapacityAndCountCrafterSlots() : void{
		$inventory = new SimpleInventory(2);
		self::assertSame(0, RedstoneComparator::getContainerSignal($inventory));
		$inventory->setItem(0, VanillaItems::STICK());
		self::assertSame(1, RedstoneComparator::getContainerSignal($inventory));
		$inventory->setItem(0, VanillaItems::STICK()->setCount(32));
		self::assertSame(4, RedstoneComparator::getContainerSignal($inventory));
		$inventory->setItem(1, VanillaItems::WATER_BUCKET());
		self::assertSame(11, RedstoneComparator::getContainerSignal($inventory));
		$inventory->setMaxStackSize(32);
		self::assertSame(15, RedstoneComparator::getContainerSignal($inventory));

		$crafter = new CrafterInventory(new Position(0, 64, 0, $this->world));
		self::assertSame(0, RedstoneComparator::getContainerSignal($crafter));
		self::assertTrue($crafter->setSlotDisabled(0, true));
		$crafter->setItem(1, VanillaItems::APPLE());
		self::assertSame(2, RedstoneComparator::getContainerSignal($crafter));
		$crafter->setItem(1, VanillaItems::APPLE()->setCount(64));
		self::assertSame(2, RedstoneComparator::getContainerSignal($crafter));
		$crafter->setDisabledSlots(0x1ff);
		self::assertSame(9, RedstoneComparator::getContainerSignal($crafter));
	}

	public function testCalibratedSensorDoesNotEmitOnItsInputFace() : void{
		$sensor = VanillaBlocks::CALIBRATED_SCULK_SENSOR()
			->setFacing(Facing::WEST)
			->setPhase(SculkSensorPhase::ACTIVE)
			->setOutputSignalStrength(7);
		foreach(Facing::ALL as $face){
			self::assertSame($face === Facing::EAST ? 0 : 7, RedstonePower::getOutput($sensor, $face));
			self::assertSame(0, RedstonePower::getOutput($sensor, $face, true));
		}
	}

	/** @return iterable<string, array{Vector3, int, int}> */
	public static function targetHits() : iterable{
		yield "east center" => [new Vector3(1, 0.5, 0.5), Facing::EAST, 15];
		yield "west center" => [new Vector3(0, 0.5, 0.5), Facing::WEST, 15];
		yield "up center" => [new Vector3(0.5, 1, 0.5), Facing::UP, 15];
		yield "down center" => [new Vector3(0.5, 0, 0.5), Facing::DOWN, 15];
		yield "south center" => [new Vector3(0.5, 0.5, 1), Facing::SOUTH, 15];
		yield "north center" => [new Vector3(0.5, 0.5, 0), Facing::NORTH, 15];
		yield "east middle ring" => [new Vector3(1, 0.25, 0.75), Facing::EAST, 8];
		yield "down middle ring" => [new Vector3(0.25, 0, 0.75), Facing::DOWN, 8];
		yield "north middle ring" => [new Vector3(0.25, 0.75, 0), Facing::NORTH, 8];
		yield "north edge" => [new Vector3(0, 0.5, 0), Facing::NORTH, 1];
		yield "upper corner" => [new Vector3(0, 1, 0), Facing::UP, 1];
	}

	/** @dataProvider targetHits */
	public function testTargetUsesTheHitOffsetInThePlaneOfItsFace(Vector3 $hit, int $face, int $expected) : void{
		self::assertSame($expected, Target::getHitStrength($hit, $face));
	}
}
