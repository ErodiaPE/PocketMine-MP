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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\player\Player;

final class PlayerCollisionIndexTest extends TestCase{

	/**
	 * @phpstan-template T of Entity
	 * @phpstan-param class-string<T> $class
	 * @phpstan-return T
	 */
	private static function entity(string $class, World $world, int $id) : Entity{
		$entity = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		(new \ReflectionProperty(Entity::class, "id"))->setValue($entity, $id);
		(new \ReflectionProperty(Entity::class, "location"))->setValue($entity, new Location(0, 64, 0, $world, 0, 0));
		return $entity;
	}

	public function testIndexFollowsEntities() : void{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$item = self::entity(ItemEntity::class, $world, 1);
		$player = self::entity(Player::class, $world, 2);
		$custom = self::entity(CollidingPlayer::class, $world, 3);
		foreach([$item, $player, $custom] as $entity){
			$world->addEntity($entity);
		}
		self::assertSame([1 => $item, 2 => $player, 3 => $custom], $world->getChunkEntities(0, 0));
		self::assertSame([1 => $item, 3 => $custom], $world->getPlayerCollidableChunkEntities(0, 0));

		foreach([$item, $player, $custom] as $entity){
			(new \ReflectionProperty(Entity::class, "location"))->setValue($entity, new Location(20, 64, -5, $world, 0, 0));
			$world->onEntityMoved($entity);
		}
		self::assertSame([], $world->getPlayerCollidableChunkEntities(0, 0));
		self::assertSame([1 => $item, 3 => $custom], $world->getPlayerCollidableChunkEntities(1, -1));

		$world->removeEntity($item);
		self::assertSame([3 => $custom], $world->getPlayerCollidableChunkEntities(1, -1));

		foreach([$item, $player, $custom] as $entity){ //the destructor can't clean up incomplete entities
			(new \ReflectionProperty(Entity::class, "closed"))->setValue($entity, true);
			if($entity instanceof Player){
				(new \ReflectionProperty(Player::class, "logger"))->setValue($entity, new \PrefixedLogger(self::createStub(\Logger::class), "test"));
			}
		}
	}
}

class CollidingPlayer extends Player{
	public function onCollideWithPlayer(Player $player) : void{}
}
