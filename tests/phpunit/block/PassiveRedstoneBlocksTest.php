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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\Entity;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use ReflectionProperty;

final class PassiveRedstoneBlocksTest extends TestCase{

	/** @var array<string, Block> */
	private array $blocks = [];

	private function createBlockWorld() : World&MockObject{
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturnCallback(static fn(Vector3 $pos) : bool => $pos->getFloorX() < 16);
		$getBlock = function(int $x, int $y, int $z) use ($world) : Block{
			$block = clone ($this->blocks["$x:$y:$z"] ?? VanillaBlocks::AIR());
			$block->position($world, $x, $y, $z);
			return $block;
		};
		$world->method("getBlockAt")->willReturnCallback($getBlock);
		$world->method("getBlock")->willReturnCallback(static fn(Vector3 $pos) : Block => $getBlock($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()));
		$world->method("setBlock")->willReturnCallback(function(Vector3 $pos, Block $block) : void{
			self::assertLessThan(16, $pos->getFloorX());
			$this->blocks["{$pos->getFloorX()}:{$pos->getFloorY()}:{$pos->getFloorZ()}"] = clone $block;
		});
		return $world;
	}

	/** @return iterable<string, array{PoweredRail|ActivatorRail, PoweredRail|ActivatorRail}> */
	public static function railTypes() : iterable{
		yield "powered" => [VanillaBlocks::POWERED_RAIL(), VanillaBlocks::ACTIVATOR_RAIL()];
		yield "activator" => [VanillaBlocks::ACTIVATOR_RAIL(), VanillaBlocks::POWERED_RAIL()];
	}

	#[DataProvider("railTypes")]
	public function testRailPowerAcrossSlopeAndUpToEightLinks(PoweredRail|ActivatorRail $rail, PoweredRail|ActivatorRail $otherType) : void{
		$world = $this->createBlockWorld();
		for($x = 0; $x <= 10; ++$x){
			$y = $x > 4 ? 2 : 1;
			$world->setBlock(new Vector3($x, $y - 1, 0), VanillaBlocks::STONE());
			$block = clone ($x === 10 ? $otherType : $rail);
			$block->setShape($x === 4 ? BlockLegacyMetadata::RAIL_ASCENDING_EAST : BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST);
			$world->setBlock(new Vector3($x, $y, 0), $block);
		}
		$source = new Vector3(0, 2, 0);
		$world->setBlock($source, VanillaBlocks::REDSTONE());
		$world->getBlockAt(0, 1, 0)->onNearbyBlockChange();
		for($x = 0; $x <= 10; ++$x){
			$block = $world->getBlockAt($x, $x > 4 ? 2 : 1, 0);
			self::assertInstanceOf($x === 10 ? $otherType::class : $rail::class, $block);
			self::assertSame($x <= 8, $block->isPowered(), "Rail $x");
		}
		$secondSource = new Vector3(9, 3, 0);
		$world->setBlock($secondSource, VanillaBlocks::REDSTONE());
		$world->getBlockAt(9, 2, 0)->onNearbyBlockChange();
		$boundary = $world->getBlockAt(10, 2, 0);
		self::assertInstanceOf($otherType::class, $boundary);
		self::assertFalse($boundary->isPowered());

		$world->setBlock($source, VanillaBlocks::AIR());
		$world->getBlockAt(0, 1, 0)->onNearbyBlockChange();
		$first = $world->getBlockAt(0, 1, 0);
		self::assertInstanceOf($rail::class, $first);
		self::assertFalse($first->isPowered());
		$world->setBlock($secondSource, VanillaBlocks::AIR());
		$world->getBlockAt(9, 2, 0)->onNearbyBlockChange();
		for($x = 0; $x <= 8; ++$x){
			$block = $world->getBlockAt($x, $x > 4 ? 2 : 1, 0);
			self::assertInstanceOf($rail::class, $block);
			self::assertFalse($block->isPowered());
		}
	}

	public function testTripwireCollisionPowersBothHooksUntilEntityLeaves() : void{
		$world = $this->createBlockWorld();
		$world->setBlock(new Vector3(0, 0, 0), VanillaBlocks::TRIPWIRE_HOOK()->setFacing(Facing::EAST));
		$world->setBlock(new Vector3(1, 0, 0), VanillaBlocks::TRIPWIRE());
		$world->setBlock(new Vector3(2, 0, 0), VanillaBlocks::TRIPWIRE_HOOK()->setFacing(Facing::WEST));

		$entity = self::createStub(Entity::class);
		(new ReflectionProperty(Entity::class, "closed"))->setValue($entity, true);
		$entity->method("isAlive")->willReturn(true);
		$entity->method("getBoundingBox")->willReturn(new AxisAlignedBB(1, 0.1, 0, 2, 1, 1));
		$world->method("getNearbyEntities")->willReturnOnConsecutiveCalls([$entity], []);
		$world->expects(self::exactly(2))->method("scheduleDelayedBlockUpdate")->with(self::callback(static fn(Vector3 $pos) : bool => $pos->equals(new Vector3(1, 0, 0))), 10);

		$world->getBlockAt(1, 0, 0)->onPostPlace();
		$wire = $world->getBlockAt(1, 0, 0);
		self::assertInstanceOf(Tripwire::class, $wire);
		self::assertTrue($wire->isConnected());
		self::assertFalse($wire->onEntityInside($entity));
		$this->assertHookState($world, 0, true, true);
		$this->assertHookState($world, 2, true, true);

		$world->getBlockAt(1, 0, 0)->onScheduledUpdate();
		$this->assertHookState($world, 0, true, true);
		$world->getBlockAt(1, 0, 0)->onScheduledUpdate();
		$this->assertHookState($world, 0, true, false);
		$this->assertHookState($world, 2, true, false);

		$world->setBlock(new Vector3(1, 0, 0), VanillaBlocks::AIR());
		foreach([0, 2] as $x){
			$hook = $world->getBlockAt($x, 0, 0);
			self::assertInstanceOf(TripwireHook::class, $hook);
			$hook->updateLine();
			$this->assertHookState($world, $x, false, false);
		}
	}

	public function testDisarmedWireDoesNotConnectOrTrigger() : void{
		$world = $this->createBlockWorld();
		$world->setBlock(new Vector3(0, 0, 0), VanillaBlocks::TRIPWIRE_HOOK()->setFacing(Facing::EAST));
		$world->setBlock(new Vector3(1, 0, 0), VanillaBlocks::TRIPWIRE()->setDisarmed(true));
		$world->setBlock(new Vector3(2, 0, 0), VanillaBlocks::TRIPWIRE_HOOK()->setFacing(Facing::WEST));

		$wire = $world->getBlockAt(1, 0, 0);
		self::assertInstanceOf(Tripwire::class, $wire);
		$wire->onPostPlace();
		$wire = $world->getBlockAt(1, 0, 0);
		self::assertInstanceOf(Tripwire::class, $wire);
		self::assertFalse($wire->isConnected());
		$this->assertHookState($world, 0, false, false);
		$this->assertHookState($world, 2, false, false);
	}

	private function assertHookState(World $world, int $x, bool $connected, bool $powered) : void{
		$hook = $world->getBlockAt($x, 0, 0);
		self::assertInstanceOf(TripwireHook::class, $hook);
		self::assertSame($connected, $hook->isConnected());
		self::assertSame($powered, $hook->isPowered());
	}

	public function testDaylightSensorStartsAndReschedulesUpdates() : void{
		$world = $this->createBlockWorld();
		$world->method("getRealBlockSkyLightAt")->willReturnOnConsecutiveCalls(13, 9);
		$world->method("getSunAnglePercentage")->willReturn(0.0);
		$world->expects(self::exactly(2))->method("scheduleDelayedBlockUpdate")->with(self::callback(static fn(Vector3 $pos) : bool => $pos->equals(new Vector3(0, 0, 0))), 20);
		$world->setBlock(new Vector3(0, 0, 0), VanillaBlocks::DAYLIGHT_SENSOR());
		$world->getBlockAt(0, 0, 0)->onPostPlace();
		$sensor = $world->getBlockAt(0, 0, 0);
		self::assertInstanceOf(DaylightSensor::class, $sensor);
		self::assertSame(13, $sensor->getOutputSignalStrength());
		$sensor->onScheduledUpdate();
		$sensor = $world->getBlockAt(0, 0, 0);
		self::assertInstanceOf(DaylightSensor::class, $sensor);
		self::assertSame(9, $sensor->getOutputSignalStrength());
	}
}
