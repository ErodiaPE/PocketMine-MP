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

namespace pocketmine\entity\object;

use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\world\World;
use function count;

final class ItemBuoyancyTest extends TestCase{
	/** @var Entity[] */
	private array $entities = [];

	protected function tearDown() : void{
		foreach($this->entities as $entity){
			(new \ReflectionProperty(Entity::class, "closed"))->setValue($entity, true);
		}
		$this->entities = [];
	}

	/**
	 * @param callable(int, int, int): Block $blockAt
	 */
	private function makeWorld(callable $blockAt) : World{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("getMinY")->willReturn(-64);
		$world->method("getMaxY")->willReturn(320);
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($blockAt, $world) : Block{
			$block = clone $blockAt($x, $y, $z);
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("getBlockCollisionBoxes")->willReturn([]);
		return $world;
	}

	/** @phpstan-param class-string $class */
	private static function set(string $class, object $object, string $prop, mixed $val) : void{
		(new \ReflectionProperty($class, $prop))->setValue($object, $val);
	}

	private function makeItem(World $world, float $y, Item $item) : ItemEntity{
		$entity = (new \ReflectionClass(ItemEntity::class))->newInstanceWithoutConstructor();
		self::set(Entity::class, $entity, "id", count($this->entities) + 1);
		self::set(Entity::class, $entity, "location", new Location(0.5, $y, 0.5, $world, 0.0, 0.0));
		self::set(Entity::class, $entity, "motion", Vector3::zero());
		self::set(Entity::class, $entity, "gravity", 0.04);
		self::set(Entity::class, $entity, "drag", 0.02);
		self::set(Entity::class, $entity, "gravityEnabled", true);
		self::set(Entity::class, $entity, "fallDistance", 5.0);
		self::set(ItemEntity::class, $entity, "item", $item);
		$entity->boundingBox = new AxisAlignedBB(0.375, $y, 0.375, 0.625, $y + 0.25, 0.625);
		$this->entities[] = $entity;
		return $entity;
	}

	private function step(ItemEntity $entity) : void{
		$tryChange = new \ReflectionMethod($entity, "tryChangeMovement");
		$tryChange->invoke($entity);
		$motion = $entity->getMotion();
		$loc = $entity->getLocation();
		$newLoc = new Location($loc->x + $motion->x, $loc->y + $motion->y, $loc->z + $motion->z, $loc->getWorld(), 0.0, 0.0);
		(new \ReflectionProperty(Entity::class, "location"))->setValue($entity, $newLoc);
		$entity->boundingBox = new AxisAlignedBB(
			$newLoc->x - 0.125,
			$newLoc->y,
			$newLoc->z - 0.125,
			$newLoc->x + 0.125,
			$newLoc->y + 0.25,
			$newLoc->z + 0.125
		);
	}

	public function testItemFloatsToWaterSurfaceAndRests() : void{
		$world = $this->makeWorld(fn(int $x, int $y, int $z) : Block => match(true){
			$y < 64 => VanillaBlocks::STONE(),
			$y <= 66 => VanillaBlocks::WATER(),
			default => VanillaBlocks::AIR()
		});

		$item = $this->makeItem($world, 64.1, VanillaItems::APPLE());
		for($i = 0; $i < 120; ++$i){
			if(!$item->hasMovementUpdate()){
				break;
			}
			$this->step($item);
		}

		$expectedY = 66 + 1.0 - VanillaBlocks::WATER()->getFluidHeightPercent() - 1 / 9;
		self::assertEqualsWithDelta($expectedY, $item->getLocation()->y, 0.02);
		self::assertSame(0.0, $item->getFallDistance());
		self::assertFalse($item->hasMovementUpdate());
	}

	public function testFallingItemReversesAndFloatsInWater() : void{
		$world = $this->makeWorld(fn(int $x, int $y, int $z) : Block => $y <= 65 ? VanillaBlocks::WATER() : VanillaBlocks::AIR());
		$item = $this->makeItem($world, 64.5, VanillaItems::STICK());
		(new \ReflectionProperty(Entity::class, "motion"))->setValue($item, new Vector3(0.0, -0.3, 0.0));

		for($i = 0; $i < 30; ++$i){
			$this->step($item);
		}
		self::assertGreaterThan(0.0, $item->getMotion()->y);
	}

	public function testOnlyFireProofItemsFloatInLava() : void{
		$world = $this->makeWorld(fn(int $x, int $y, int $z) : Block => $y <= 65 ? VanillaBlocks::LAVA() : VanillaBlocks::AIR());

		$netherite = $this->makeItem($world, 64.1, VanillaItems::NETHERITE_INGOT());
		$stick = $this->makeItem($world, 64.1, VanillaItems::STICK());

		for($i = 0; $i < 20; ++$i){
			$this->step($netherite);
			$this->step($stick);
		}

		self::assertGreaterThan(64.1, $netherite->getLocation()->y);
		self::assertLessThan(64.1, $stick->getLocation()->y);
	}

	public function testDownwardBubbleColumnNotOverriddenByWaterBuoyancy() : void{
		$world = $this->makeWorld(fn(int $x, int $y, int $z) : Block => $y <= 65 ? VanillaBlocks::BUBBLE_COLUMN()->setDragDown(true) : VanillaBlocks::AIR());
		$item = $this->makeItem($world, 64.5, VanillaItems::APPLE());

		$this->step($item);
		self::assertLessThan(0.0, $item->getMotion()->y);
	}
}
