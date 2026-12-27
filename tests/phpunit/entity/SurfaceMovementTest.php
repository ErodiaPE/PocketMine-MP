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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class SurfaceMovementTest extends TestCase{
	private function makeEntity(bool $snow) : SurfaceTestVillager{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$ground = $snow ? VanillaBlocks::POWDER_SNOW() : VanillaBlocks::SLIME();
		$ground->position($world, -1, 63, 0);
		$world->method("getBlockStateIdAt")->willReturnCallback(static fn(int $x, int $y, int $z) => $x === -1 && $z === 0 && $y === 63 ? $ground->getStateId() : null);
		$world->method("getBlockAt")->willReturnCallback(static fn(int $x, int $y, int $z) => $y === 63 ? $ground : VanillaBlocks::AIR());
		$world->method("getBlock")->willReturnCallback(static function(Vector3 $position) use ($world, $ground){
			$block = $position->getFloorY() === 63 ? clone $ground : VanillaBlocks::AIR();
			$block->position($world, $position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
			return $block;
		});
		return new SurfaceTestVillager(new Location(0.1, 64, 0.5, $world, 0, 0));
	}

	public function testSnowSupportsOnlyLeatherBootsFromAbove() : void{
		$entity = $this->makeEntity(true);
		try{
			// Only the edge of the footprint rests on the snow, across the chunk boundary.
			$entity->getArmorInventory()->setBoots(VanillaItems::LEATHER_BOOTS());
			$entity->move(0, -0.08, 0);
			self::assertTrue($entity->isOnGround());
			self::assertSame(64.0, $entity->getPosition()->y);
			$entity->getArmorInventory()->setBoots(VanillaItems::IRON_BOOTS());
			$entity->move(0, -0.25, 0);
			self::assertFalse($entity->isOnGround());
			self::assertSame(63.75, $entity->getPosition()->y);
			$entity->getArmorInventory()->setBoots(VanillaItems::LEATHER_BOOTS());
			$entity->move(0, -0.25, 0);
			self::assertSame(63.5, $entity->getPosition()->y);
			$entity->move(0, 0.5, 0);
			$entity->setSneaking(true);
			$entity->move(0, -0.25, 0);
			self::assertSame(63.75, $entity->getPosition()->y);
		}finally{
			$entity->close();
		}
	}

	public function testDiagonalLandingChecksFeetAtTheSnowSurface() : void{
		$entity = $this->makeEntity(true);
		try{
			$entity->getArmorInventory()->setBoots(VanillaItems::LEATHER_BOOTS());
			$entity->move(0.3, 0.05, 0);
			$entity->move(-0.3, -0.1, 0);
			self::assertTrue($entity->isOnGround());
			self::assertEqualsWithDelta(64.0, $entity->getPosition()->y, 0.00001);
			$entity->move(0.3, 0.05, 0);
			$entity->move(-0.05, -0.1, 0);
			self::assertFalse($entity->isOnGround());
			self::assertEqualsWithDelta(63.95, $entity->getPosition()->y, 0.00001);
		}finally{
			$entity->close();
		}
	}

	public function testSlimeSlowsWalkingButNotSneakingOrBouncing() : void{
		$entity = $this->makeEntity(false);
		try{
			self::assertEqualsWithDelta(0.98 * 0.8 * 0.4, $entity->moveOnSlime(0), 0.00001);
			self::assertEqualsWithDelta(0.98 * 0.8, $entity->moveOnSlime(0.5), 0.00001);
			$entity->setSneaking(true);
			self::assertEqualsWithDelta(0.98 * 0.8, $entity->moveOnSlime(0), 0.00001);
			self::assertNull(VanillaBlocks::SLIME()->onEntityLand($entity));
		}finally{
			$entity->close();
		}
	}
}

final class SurfaceTestVillager extends Villager{
	public function move(float $dx, float $dy, float $dz) : void{
		parent::move($dx, $dy, $dz);
	}

	public function moveOnSlime(float $velocity) : float{
		$this->onGround = true;
		$this->motion = new Vector3(1, $velocity, 0);
		$this->tryChangeMovement();
		return $this->motion->x;
	}
}
