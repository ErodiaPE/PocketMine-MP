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
use pocketmine\block\tile\Hopper as TileHopper;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\event\block\BlockItemPickupEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;

final class HopperPickupTest extends TestCase{
	private int $pickupCalls = 0;
	/** @var list<int> */
	private array $collectors = [];
	/** @var list<int> */
	private array $scheduledDelays = [];
	private World $world;
	private int $tick = 100;
	/** @var array<string, TileHopper> */
	private array $tiles = [];
	/** @var list<ItemEntity> */
	private array $entities = [];
	/** @var RegisteredListener<BlockItemPickupEvent>|null */
	private ?RegisteredListener $listener = null;

	protected function setUp() : void{
		Timings::init();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->tick);
		$world = self::createMock(World::class);
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("getTileAt")->willReturnCallback(fn(int $x, int $y, int $z) : ?TileHopper => $this->tiles["$x:$y:$z"] ?? null);
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use ($world) : Block{
			$air = VanillaBlocks::AIR();
			$air->position($world, $x, $y, $z);
			return $air;
		});
		$world->method("scheduleDelayedBlockUpdate")->willReturnCallback(function(Vector3 $position, int $delay) : void{
			$this->scheduledDelays[] = $delay;
		});
		$world->expects(self::never())->method("dropItem");
		$this->world = $world;
	}

	protected function tearDown() : void{
		if($this->listener !== null){
			HandlerListManager::global()->getListFor(BlockItemPickupEvent::class)->unregister($this->listener);
		}
		foreach($this->entities as $item){
			$item->close();
		}
	}

	/** @return array{Hopper, TileHopper} */
	private function placePoweredHopper(int $x = 0) : array{
		$hopper = VanillaBlocks::HOPPER()->setPowered(true);
		$hopper->position($this->world, $x, 70, 0);
		$tile = $this->tiles["$x:70:0"] = new TileHopper($this->world, new Vector3($x, 70, 0));
		return [$hopper, $tile];
	}

	private function addItem(float $x = 0.5) : ItemEntity{
		$item = new ItemEntity(new Location($x, 71.5, 0.5, $this->world, 0, 0), VanillaItems::APPLE()->setCount(3));
		$this->entities[] = $item;
		return $item;
	}

	/** @param \Closure(BlockItemPickupEvent) : void $handler */
	private function onPickup(\Closure $handler) : void{
		$this->listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		HandlerListManager::global()->getListFor(BlockItemPickupEvent::class)->register($this->listener);
	}

	public function testPoweredHopperOffersOnlyQuantityThatFits() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$inventory = $tile->getInventory();
		for($slot = 0; $slot < $inventory->getSize(); ++$slot){
			$inventory->setItem($slot, VanillaItems::APPLE()->setCount($slot === 0 ? 63 : 64));
		}
		$offers = [];
		$this->onPickup(static function(BlockItemPickupEvent $event) use ($hopper, $item, $inventory, &$offers) : void{
			self::assertEquals($hopper->getPosition(), $event->getBlock()->getPosition());
			self::assertSame($item, $event->getOrigin());
			self::assertSame($inventory, $event->getInventory());
			$offers[] = $event->getItem();
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertCount(1, $offers);
		self::assertTrue($offers[0]->equalsExact(VanillaItems::APPLE()));
		self::assertSame(64, $inventory->getItem(0)->getCount());
		self::assertSame(2, $item->getItem()->getCount());
		self::assertFalse($item->isFlaggedForDespawn());
	}

	public function testCancelledPickupLeavesStackEligibleForLaterPickup() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$this->onPickup(function(BlockItemPickupEvent $event) : void{
			if(++$this->pickupCalls === 1){
				$event->cancel();
			}
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertSame(1, $this->pickupCalls);
		self::assertSame([1, 8], $this->scheduledDelays);
		self::assertSame([], $tile->getInventory()->getContents());
		self::assertSame(3, $item->getItem()->getCount());
		self::assertFalse($item->isFlaggedForDespawn());

		$this->tick += 8;
		$hopper->onScheduledUpdate();

		self::assertSame(2, $this->pickupCalls);
		self::assertSame(3, $tile->getInventory()->getItem(0)->getCount());
		self::assertTrue($item->isFlaggedForDespawn());
	}

	public function testListenerMovingStackOutOfIntakeAbortsPickup() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$this->onPickup(static function(BlockItemPickupEvent $event) : void{
			self::assertTrue($event->getOrigin()->teleport(new Vector3(0.5, 72.5, 0.5)));
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertSame(72.5, $item->getPosition()->y);
		self::assertSame([], $tile->getInventory()->getContents());
		self::assertSame(3, $item->getItem()->getCount());
		self::assertFalse($item->isFlaggedForDespawn());
	}

	public function testListenerChangingOriginalStackAbortsPickup() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$this->onPickup(static function(BlockItemPickupEvent $event) use ($item) : void{
			self::assertSame($item, $event->getOrigin());
			$item->setStackSize(2);
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertSame(2, $item->getItem()->getCount());
		self::assertSame([], $tile->getInventory()->getContents());
		self::assertFalse($item->isFlaggedForDespawn());
	}

	public function testSecondHopperCannotCollectSameEntityDuringPickupEvent() : void{
		[$first, $firstTile] = $this->placePoweredHopper();
		[$second, $secondTile] = $this->placePoweredHopper(1);
		$item = $this->addItem(1.0);
		$this->onPickup(function(BlockItemPickupEvent $event) use ($second) : void{
			$this->collectors[] = $event->getBlock()->getPosition()->getFloorX();
			if($this->collectors === [0]){
				$second->onScheduledUpdate();
				$event->cancel();
			}
		});

		$first->onEntityInside($item);
		$second->onEntityInside($item);
		$first->onScheduledUpdate();

		self::assertSame([0], $this->collectors);
		self::assertSame([], $firstTile->getInventory()->getContents());
		self::assertSame([], $secondTile->getInventory()->getContents());
		self::assertFalse($item->isFlaggedForDespawn());

		++$this->tick;
		$second->onEntityInside($item);
		$second->onScheduledUpdate();

		self::assertSame([0, 1], $this->collectors);
		self::assertSame(3, $secondTile->getInventory()->getItem(0)->getCount());
		self::assertTrue($item->isFlaggedForDespawn());
	}

	public function testFullHopperDoesNotOfferPickup() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$inventory = $tile->getInventory();
		for($slot = 0; $slot < $inventory->getSize(); ++$slot){
			$inventory->setItem($slot, VanillaItems::APPLE()->setCount(64));
		}
		$this->onPickup(static function(BlockItemPickupEvent $event) : void{
			self::fail("No items fit in the hopper");
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertSame(64, $inventory->getItem(0)->getCount());
		self::assertSame(3, $item->getItem()->getCount());
		self::assertFalse($item->isFlaggedForDespawn());
	}

	public function testInfinitePickupDelayPreventsPickup() : void{
		[$hopper, $tile] = $this->placePoweredHopper();
		$item = $this->addItem();
		$item->setPickupDelay(ItemEntity::NEVER_DESPAWN);
		$this->onPickup(static function(BlockItemPickupEvent $event) : void{
			self::fail("An item with infinite pickup delay cannot be picked up");
		});

		$hopper->onEntityInside($item);
		$hopper->onScheduledUpdate();

		self::assertSame([], $tile->getInventory()->getContents());
		self::assertSame(3, $item->getItem()->getCount());
		self::assertFalse($item->isFlaggedForDespawn());
	}
}
