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
use pocketmine\entity\object\ExperienceOrb;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\Server;
use pocketmine\world\World;
use function array_map;
use function array_sum;
use function count;
use function max;

final class ExperienceOrbTest extends TestCase{
	private World $world;
	private Vector3 $pos;

	protected function setUp() : void{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()
			->onlyMethods(["getServer", "isLoaded", "addEntity", "removeEntity", "getEntity", "getViewersForPosition", "getNearestEntity", "getNearbyEntities", "getMinY", "getBlockAt"])->getMock();
		$world->method("getServer")->willReturn(self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
		$world->method("getEntity")->willReturnCallback(static fn(int $id) => $world->updateEntities[$id] ?? null);
		$this->world = $world;
		$this->pos = new Vector3(15.9, 64, 0);
	}

	protected function tearDown() : void{
		foreach($this->world->updateEntities as $orb){
			$orb->close();
		}
		$this->world->updateEntities = [];
	}

	public function testFarmBurst() : void{
		for($i = 0; $i < 100; ++$i){
			$this->world->dropExperience($this->pos, 5);
		}
		$orbs = $this->world->updateEntities;
		self::assertCount(10, $orbs);
		self::assertSame(300, 100 * count(ExperienceOrb::splitIntoOrbSizes(5)));
		foreach($orbs as $orb){
			self::assertInstanceOf(ExperienceOrb::class, $orb);
			self::assertSame(50, $orb->getXpValue());
			self::assertSame(50, $orb->saveNBT()->getShort(ExperienceOrb::TAG_VALUE_PC));
		}
	}

	public function testBoundariesAndConservation() : void{
		foreach([-1, 0, 1, 5, 49, 50, 51, 72, 73, 100, 2477, 32768, 100000] as $i => $xp){
			$orbs = $this->world->dropExperience($this->pos->add($i * 3, 0, 0), $xp);
			self::assertSame(max(0, $xp), array_sum(array_map(static fn(ExperienceOrb $orb) => $orb->getXpValue(), $orbs)));
			self::assertLessThanOrEqual(count(ExperienceOrb::splitIntoOrbSizes($xp)), count($orbs));
		}
	}

	public function testMergeGuards() : void{
		$drop = fn() => $this->world->dropExperience($this->pos, 5)[0];
		$first = $drop();
		self::assertSame($first, $this->world->dropExperience($this->pos->add(0.3, 0, 0), 5)[0]);
		self::assertSame(10, $first->getXpValue());
		self::assertNotSame($first, $this->world->dropExperience($this->pos->add(2, 0, 0), 5)[0]);
		$first->flagForDespawn();
		$second = $drop();
		self::assertNotSame($first, $second);
		$second->setDespawnDelay(1);
		$third = $drop();
		self::assertNotSame($second, $third);
		$third->setTargetPlayer(self::createStub(OrbTestHuman::class));
		$fourth = $drop();
		self::assertNotSame($third, $fourth);
		$fourth->close();
		self::assertNotSame($fourth, $drop());
	}

	public function testBlockedTargetDoesNotPreventAttraction() : void{
		$blocked = self::createStub(OrbTestHuman::class);
		$blocked->method("isAlive")->willReturn(true);
		$blocked->method("getXpManager")->willReturn(self::createStub(ExperienceManager::class));
		$farmer = self::createStub(OrbTestHuman::class);
		$farmer->method("isAlive")->willReturn(true);
		$location = new Location(18, 64, 0, $this->world, 0, 0);
		(new \ReflectionProperty(Entity::class, "location"))->setValue($farmer, $location);
		$farmer->method("getPosition")->willReturn($location);
		$manager = self::createStub(ExperienceManager::class);
		$manager->method("canAttractXpOrbs")->willReturn(true);
		$farmer->method("getXpManager")->willReturn($manager);
		$this->world->method("getNearestEntity")->willReturn($blocked);
		$this->world->method("getNearbyEntities")->willReturn([$farmer]);
		$orb = $this->world->dropExperience($this->pos, 5)[0];
		$orb->setMotion(Vector3::zero());
		(new \ReflectionMethod(ExperienceOrb::class, "entityBaseTick"))->invoke($orb, 2);
		self::assertTrue($orb->hasTargetPlayer());
		self::assertGreaterThan(0, $orb->getMotion()->x);
		self::assertFalse($orb->isFlaggedForDespawn());
	}

	public function testPickupAtContactOnSecondTickOnlyOnce() : void{
		$human = self::createStub(OrbTestHuman::class);
		$human->method("isAlive")->willReturn(true);
		$human->method("getBoundingBox")->willReturn(new AxisAlignedBB(15, 64, -1, 16, 66, 1));
		$human->method("getPosition")->willReturn(new \pocketmine\world\Position(15.9, 64, 0, $this->world));
		$manager = $this->createMock(ExperienceManager::class);
		$manager->method("canAttractXpOrbs")->willReturn(true);
		$manager->method("canPickupXp")->willReturn(true);
		$manager->expects(self::once())->method("onPickupXp")->with(10);
		$human->method("getXpManager")->willReturn($manager);
		$this->world->method("getNearestEntity")->willReturn($human);
		$orb = $this->world->dropExperience($this->pos, 10)[0];
		$tick = new \ReflectionMethod(ExperienceOrb::class, "entityBaseTick");
		$tick->invoke($orb);
		self::assertFalse($orb->isFlaggedForDespawn());
		$tick->invoke($orb);
		self::assertTrue($orb->isFlaggedForDespawn());
		$tick->invoke($orb);
	}
}

abstract class OrbTestHuman extends Human{
	public function __destruct(){}
}
