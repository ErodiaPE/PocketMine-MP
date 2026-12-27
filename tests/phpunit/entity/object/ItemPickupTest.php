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
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityItemPickupEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;
use function count;

final class ItemPickupTest extends TestCase{

	private World $world;
	/** @var Entity[] */
	private array $entities = [];
	/** @var RegisteredListener<EntityItemPickupEvent>|null */
	private ?RegisteredListener $listener = null;

	protected function setUp() : void{
		$this->world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
	}

	protected function tearDown() : void{
		if($this->listener !== null){
			HandlerListManager::global()->getListFor(EntityItemPickupEvent::class)->unregister($this->listener);
			$this->listener = null;
		}
		foreach($this->entities as $entity){ //the destructor can't clean up incomplete entities
			self::set(Entity::class, $entity, "closed", true);
		}
		$this->entities = [];
	}

	/** @phpstan-param class-string $class */
	private static function set(string $class, object $object, string $property, mixed $value) : void{
		(new \ReflectionProperty($class, $property))->setValue($object, $value);
	}

	/**
	 * @phpstan-template T of Entity
	 * @phpstan-param class-string<T> $class
	 * @phpstan-return T
	 */
	private function entity(string $class, float $x, ?World $world = null) : Entity{
		$entity = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		$entity->lastUpdate = $entity instanceof Player ? 1 : 0;
		self::set(Entity::class, $entity, "id", count($this->entities) + 1);
		self::set(Entity::class, $entity, "location", new Location($x, 64, 0, $world ?? $this->world, 0, 0));
		$entity->boundingBox = new AxisAlignedBB($x - 0.125, 64, -0.125, $x + 0.125, 64.25, 0.125);
		$this->entities[] = $entity;
		return $entity;
	}

	private function item() : ItemEntity{
		$item = $this->entity(ItemEntity::class, 0);
		self::set(ItemEntity::class, $item, "item", VanillaItems::APPLE());
		return $item;
	}

	private function player(float $x, GameMode $gamemode = GameMode::SURVIVAL, ?World $world = null) : Player{
		$player = $this->entity(Player::class, $x, $world);
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));
		self::set(Entity::class, $player, "server", $server);
		$player->spawned = true;
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		self::set(NetworkSession::class, $session, "connected", true);
		self::set(NetworkSession::class, $session, "disconnectGuard", false);
		self::set(Player::class, $player, "networkSession", $session);
		self::set(Player::class, $player, "gamemode", $gamemode);
		self::set(Player::class, $player, "logger", new \PrefixedLogger(self::createStub(\Logger::class), "test"));
		self::set(Human::class, $player, "inventory", new PlayerInventory($player));
		self::set(Human::class, $player, "offHandInventory", new PlayerOffHandInventory($player));
		return $player;
	}

	private static function apples(Player $player) : int{
		$count = 0;
		foreach([$player->getInventory(), $player->getOffHandInventory()] as $inventory){
			foreach($inventory->getContents() as $item){
				if($item->getTypeId() === VanillaItems::APPLE()->getTypeId()){
					$count += $item->getCount();
				}
			}
		}
		return $count;
	}

	/** @phpstan-param \Closure(EntityItemPickupEvent) : void $handler */
	private function onPickup(\Closure $handler) : void{
		$this->listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		HandlerListManager::global()->getListFor(EntityItemPickupEvent::class)->register($this->listener);
	}

	/**
	 * @return bool[][]
	 * @phpstan-return array<string, array{bool}>
	 */
	public static function orderProvider() : array{
		return ["near first" => [false], "far first" => [true]];
	}

	/** @dataProvider orderProvider */
	public function testNearestPlayerWins(bool $reverse) : void{
		$item = $this->item();
		$near = $this->player(0.5);
		$far = $this->player(1.0);

		$item->pickUpByNearestPlayer($reverse ? [$far, $near] : [$near, $far]);

		self::assertSame(1, self::apples($near));
		self::assertSame(0, self::apples($far));
		self::assertTrue($item->isFlaggedForDespawn());
	}

	/** @dataProvider orderProvider */
	public function testTickCollectsBothCollisionsWhenDelayExpires(bool $nearFirst) : void{
		$item = $this->item();
		$near = $this->player(0.5);
		$far = $this->player(1.0);
		self::set(World::class, $this->world, "tickingEntities", true);
		$item->setPickupDelay(1);
		$item->onCollideWithPlayer($nearFirst ? $near : $far);
		$item->setPickupDelay(0);
		$item->onCollideWithPlayer($nearFirst ? $far : $near);
		self::assertSame(0, self::apples($far) + self::apples($near));

		self::set(World::class, $this->world, "tickingEntities", false);
		(new \ReflectionMethod(World::class, "resolveItemPickups"))->invoke($this->world, 1);
		self::assertSame(1, self::apples($near));
		self::assertSame(0, self::apples($far));
	}

	public function testDelayExpiresAfterSkippedTicks() : void{
		$item = $this->item();
		$near = $this->player(0.1);
		$far = $this->player(1.0);
		$near->lastUpdate = $far->lastUpdate = 5;
		self::set(World::class, $this->world, "tickingEntities", true);
		$item->setPickupDelay(4);
		$item->onCollideWithPlayer($near);
		$item->setPickupDelay(0);
		$item->onCollideWithPlayer($far);
		self::set(World::class, $this->world, "tickingEntities", false);
		(new \ReflectionMethod(World::class, "resolveItemPickups"))->invoke($this->world, 5);
		self::assertSame(1, self::apples($near));
		self::assertSame(0, self::apples($far));
	}

	public function testPlayerMovedByPickupListenerIsNoLongerEligible() : void{
		$item = $this->item();
		$near = $this->player(0.1);
		$far = $this->player(1.0);
		$this->onPickup(function(EntityItemPickupEvent $event) use ($near) : void{
			if($event->getEntity() === $near){
				$near->boundingBox->offset(10, 0, 0);
			}
		});
		$item->pickUpByNearestPlayer([$far, $near]);
		self::assertSame(0, self::apples($near));
		self::assertSame(1, self::apples($far));
	}

	public function testMovingItemRechecksPlayersWhoAlreadyTicked() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$this->world = $world;
		$item = $this->item();
		$near = $this->player(0.1);
		$far = $this->player(1.0);
		$world->method("getPlayers")->willReturn([$near, $far]);
		$world->method("getNearbyEntities")->willReturn([$near, $far]);
		self::set(ItemEntity::class, $item, "lastMovementTick", 123);
		$item->pickUpByNearestPlayer([$far->getId() => $far], 123);
		self::assertSame(1, self::apples($near));
		self::assertSame(0, self::apples($far));
	}

	public function testCancelledPickupRechecksRangeAfterMovingDrop() : void{
		$item = $this->item();
		$near = $this->player(0.1);
		$far = $this->player(1.0);
		$this->onPickup(function(EntityItemPickupEvent $event) use ($item, $near) : void{
			if($event->getEntity() === $near){
				$event->cancel();
				$item->boundingBox->offset(10, 0, 0);
			}
		});
		$item->pickUpByNearestPlayer([$far, $near]);
		self::assertSame(0, self::apples($near) + self::apples($far));
		self::assertFalse($item->isFlaggedForDespawn());
	}

	public function testTieGivesTheItemToExactlyOnePlayer() : void{
		$item = $this->item();
		$left = $this->player(-0.5);
		$right = $this->player(0.5);

		$item->pickUpByNearestPlayer([$left, $right]);

		self::assertSame(1, self::apples($left) + self::apples($right));
		self::assertTrue($item->isFlaggedForDespawn());
	}

	/** @dataProvider orderProvider */
	public function testFullInventoryFallsBackToNextPlayer(bool $reverse) : void{
		$item = $this->item();
		$full = $this->player(0.5);
		for($i = 0, $size = $full->getInventory()->getSize(); $i < $size; ++$i){
			$full->getInventory()->setItem($i, VanillaItems::STICK()->setCount(64));
		}
		$far = $this->player(1.0);

		$item->pickUpByNearestPlayer($reverse ? [$far, $full] : [$full, $far]);

		self::assertSame(0, self::apples($full));
		self::assertSame(1, self::apples($far));
	}

	public function testSpectatorAndOtherWorldAreIgnored() : void{
		$item = $this->item();
		$spectator = $this->player(0.1, GameMode::SPECTATOR);
		$elsewhere = $this->player(0.2, GameMode::SURVIVAL, (new \ReflectionClass(World::class))->newInstanceWithoutConstructor());
		$far = $this->player(1.0);

		$item->pickUpByNearestPlayer([$spectator, $elsewhere, $far]);

		self::assertSame(0, self::apples($spectator));
		self::assertSame(0, self::apples($elsewhere));
		self::assertSame(1, self::apples($far));
	}

	/**
	 * @return int[][]
	 * @phpstan-return array<string, array{int}>
	 */
	public static function delayProvider() : array{
		return ["pending" => [1], "infinite" => [ItemEntity::NEVER_DESPAWN]];
	}

	/** @dataProvider delayProvider */
	public function testPickupDelayBlocksPickup(int $delay) : void{
		$item = $this->item();
		$item->setPickupDelay($delay);
		$player = $this->player(0.5);

		$item->pickUpByNearestPlayer([$player]);

		self::assertSame(0, self::apples($player));
		self::assertFalse($item->isFlaggedForDespawn());
	}

	/** @dataProvider orderProvider */
	public function testCancelledPickupFallsBackToNextPlayer(bool $reverse) : void{
		$item = $this->item();
		$near = $this->player(0.5);
		$far = $this->player(1.0);
		$asked = [];
		$this->onPickup(function(EntityItemPickupEvent $event) use ($near, &$asked) : void{
			$asked[] = $event->getEntity();
			if($event->getEntity() === $near){
				$event->cancel();
			}
		});

		$item->pickUpByNearestPlayer($reverse ? [$far, $near] : [$near, $far]);

		self::assertSame([$near, $far], $asked);
		self::assertSame(0, self::apples($near));
		self::assertSame(1, self::apples($far));
	}

	public function testOffHandStackIsFilledFirst() : void{
		$item = $this->item();
		$player = $this->player(0.5);
		$player->getOffHandInventory()->setItem(0, VanillaItems::APPLE());

		$item->pickUpByNearestPlayer([$player]);

		self::assertSame(2, $player->getOffHandInventory()->getItem(0)->getCount());
		self::assertSame([], $player->getInventory()->getContents());
	}
}
