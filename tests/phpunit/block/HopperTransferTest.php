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
use pocketmine\block\inventory\BrewingStandInventory;
use pocketmine\block\tile\Barrel as TileBarrel;
use pocketmine\block\tile\BrewingStand as TileBrewingStand;
use pocketmine\block\tile\DecoratedPot as TileDecoratedPot;
use pocketmine\block\tile\Hopper as TileHopper;
use pocketmine\block\tile\NormalFurnace as TileNormalFurnace;
use pocketmine\block\tile\Tile;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\object\ItemEntity;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Inventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class HopperTransferTest extends TestCase{
	private int $tick = 100;
	private bool $loadEastChunk = true;
	private bool $powerFromWest = false;
	/** @var array<string, Tile> */
	private array $tiles = [];
	/** @var list<string> */
	private array $tileLookups = [];
	/** @var list<int> */
	private array $delays = [];

	private function createWorld() : World{
		Timings::init();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->tick);
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		$world->method("isInWorld")->willReturnCallback(static fn(int $x, int $y, int $z) : bool => $y >= -64 && $y < 320);
		$world->method("isChunkLoaded")->willReturnCallback(fn(int $x, int $z) : bool => $z === 0 && ($x === 0 || ($x === 1 && $this->loadEastChunk)));
		$world->method("isInLoadedTerrain")->willReturnCallback(static fn(Vector3 $position) : bool =>
			$world->isChunkLoaded($position->getFloorX() >> 4, $position->getFloorZ() >> 4));
		$world->method("getTileAt")->willReturnCallback(function(int $x, int $y, int $z) : ?Tile{
			$key = "$x:$y:$z";
			$this->tileLookups[] = $key;
			return $this->tiles[$key] ?? null;
		});
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($world) : Block{
			$block = $this->powerFromWest && $x === 14 && $y === 70 && $z === 0 ? VanillaBlocks::REDSTONE() : VanillaBlocks::AIR();
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("scheduleDelayedBlockUpdate")->willReturnCallback(function(Vector3 $position, int $delay) : void{
			$this->delays[] = $delay;
		});
		$world->expects(self::never())->method("dropItem");
		return $world;
	}

	public function testPowerAndSavedToggleBitDoNotStopTransfers() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST)->setPowered(true);
		$hopper->position($world, 15, 70, 0);
		$tile = $this->tiles["15:70:0"] = new TileHopper($world, new Vector3(15, 70, 0));
		$target = $this->tiles["16:70:0"] = new TileBarrel($world, new Vector3(16, 70, 0));
		$tile->getInventory()->setItem(0, VanillaItems::APPLE());
		$this->powerFromWest = true;
		$hopper->onScheduledUpdate();
		self::assertSame([], $tile->getInventory()->getContents());
		self::assertTrue($target->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
	}

	public function testPushAndPullAfterCooldown() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST);
		$hopper->position($world, 15, 70, 0);
		$tile = $this->tiles["15:70:0"] = new TileHopper($world, new Vector3(15, 70, 0));
		$top = $this->tiles["15:71:0"] = new TileBarrel($world, new Vector3(15, 71, 0));
		$target = $this->tiles["16:70:0"] = new TileBarrel($world, new Vector3(16, 70, 0));
		$tile->getInventory()->setItem(0, VanillaItems::APPLE()->setCount(3));
		$top->getInventory()->setItem(0, VanillaItems::POTATO()->setCount(2));

		$hopper->onScheduledUpdate();
		self::assertSame(2, $tile->getInventory()->getItem(0)->getCount());
		self::assertTrue($tile->getInventory()->getItem(1)->equalsExact(VanillaItems::POTATO()));
		self::assertTrue($target->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertSame(1, $top->getInventory()->getItem(0)->getCount());
		self::assertSame(8, $tile->getTransferCooldown());

		$this->tick = 107;
		$hopper->onScheduledUpdate();
		self::assertSame(1, $target->getInventory()->getItem(0)->getCount());
		$this->tick = 108;
		$hopper->onScheduledUpdate();
		self::assertSame(2, $target->getInventory()->getItem(0)->getCount());
		self::assertSame(2, $tile->getInventory()->getItem(1)->getCount());
		self::assertTrue($top->getInventory()->getItem(0)->isNull());
	}

	public function testUnloadedOutputIsSkippedAndReconnectedByNeighbourUpdate() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST);
		$hopper->position($world, 15, 70, 0);
		$tile = $this->tiles["15:70:0"] = new TileHopper($world, new Vector3(15, 70, 0));
		$tile->getInventory()->setItem(0, VanillaItems::APPLE());

		$this->loadEastChunk = false;
		$hopper->onScheduledUpdate();
		self::assertNotContains("16:70:0", $this->tileLookups);
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));

		$target = $this->tiles["16:70:0"] = new TileBarrel($world, new Vector3(16, 70, 0));
		$this->loadEastChunk = true;
		$hopper->onNearbyBlockChange();
		$hopper->onScheduledUpdate();
		self::assertTrue($target->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertTrue($tile->getInventory()->getItem(0)->isNull());
	}

	public function testPoweredHopperDoesNotPullFurnaceInputsAndPushesFuel() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST)->setPowered(true);
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$source = $this->tiles["0:71:0"] = new TileNormalFurnace($world, new Vector3(0, 71, 0));
		$target = $this->tiles["1:70:0"] = new TileNormalFurnace($world, new Vector3(1, 70, 0));
		$tile->getInventory()->setContents([VanillaItems::APPLE(), VanillaItems::COAL()]);
		$source->getInventory()->setSmelting(VanillaItems::RAW_IRON());
		$source->getInventory()->setResult(VanillaItems::IRON_INGOT());

		$hopper->onScheduledUpdate();
		self::assertTrue($target->getInventory()->getFuel()->equalsExact(VanillaItems::COAL()));
		self::assertTrue($target->getInventory()->getSmelting()->isNull());
		self::assertTrue($source->getInventory()->getSmelting()->equalsExact(VanillaItems::RAW_IRON()));
		self::assertTrue($tile->getInventory()->getItem(1)->equalsExact(VanillaItems::IRON_INGOT()));
	}

	public function testDestinationReplacementRestoresSourceStack() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST);
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$target = $this->tiles["1:70:0"] = new TileBarrel($world, new Vector3(1, 70, 0));
		$tile->getInventory()->setItem(0, VanillaItems::APPLE()->setCount(2));
		$tile->getInventory()->getListeners()->add(CallbackInventoryListener::onAnyChange(function(Inventory $inventory) : void{
			unset($this->tiles["1:70:0"]);
		}));

		$hopper->onScheduledUpdate();
		self::assertSame(2, $tile->getInventory()->getItem(0)->getCount());
		self::assertTrue($target->getInventory()->getItem(0)->isNull());
		self::assertSame(0, $tile->getTransferCooldown());
	}

	public function testSynchronousSourceRestorationDoesNotDuplicate() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST);
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$target = $this->tiles["1:70:0"] = new TileBarrel($world, new Vector3(1, 70, 0));
		$original = VanillaItems::APPLE()->setCount(3)->setCustomName("restored");
		$tile->getInventory()->setItem(0, $original);
		$tile->getInventory()->getListeners()->add(CallbackInventoryListener::onAnyChange(static function(Inventory $inventory) use ($original) : void{
			if($inventory->getItem(0)->getCount() < $original->getCount()){
				$inventory->setItem(0, $original);
			}
		}));

		$hopper->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact($original));
		self::assertSame([], $target->getInventory()->getContents());
	}

	public function testBrewingStandExtractionLeavesFuelAndIngredients() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER();
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$stand = $this->tiles["0:71:0"] = new TileBrewingStand($world, new Vector3(0, 71, 0));
		$inventory = $stand->getInventory();
		$inventory->setItem(BrewingStandInventory::SLOT_INGREDIENT, VanillaItems::SUGAR());
		$inventory->setItem(BrewingStandInventory::SLOT_FUEL, VanillaItems::BLAZE_POWDER());
		$inventory->setItem(BrewingStandInventory::SLOT_BOTTLE_RIGHT, VanillaItems::GLASS_BOTTLE());
		$hopper->onScheduledUpdate();
		$this->tick += 8;
		$hopper->onScheduledUpdate();
		self::assertTrue($inventory->getItem(BrewingStandInventory::SLOT_INGREDIENT)->equalsExact(VanillaItems::SUGAR()));
		self::assertTrue($inventory->getItem(BrewingStandInventory::SLOT_FUEL)->equalsExact(VanillaItems::BLAZE_POWDER()));
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::GLASS_BOTTLE()));
		$inventory->setItem(BrewingStandInventory::SLOT_INGREDIENT, VanillaItems::GLASS_BOTTLE());
		++$this->tick;
		$hopper->onScheduledUpdate();
		self::assertTrue($inventory->isSlotEmpty(BrewingStandInventory::SLOT_INGREDIENT));
		self::assertSame(2, $tile->getInventory()->getItem(0)->getCount());
	}

	public function testPotTransfersOneMatchingItemInEachDirection() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER()->setFacing(Facing::EAST);
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$source = $this->tiles["0:71:0"] = new TileDecoratedPot($world, new Vector3(0, 71, 0));
		$target = $this->tiles["1:70:0"] = new TileDecoratedPot($world, new Vector3(1, 70, 0));
		$item = VanillaItems::APPLE()->setCustomName("stored");
		$target->setItem((clone $item)->setCount(63));
		$source->setItem((clone $item)->setCount(2));
		$tile->getInventory()->setContents([VanillaItems::APPLE(), $item]);
		$hopper->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertTrue($tile->getInventory()->getItem(1)->equalsExact($item));
		self::assertTrue($source->getItem()?->equalsExact($item));
		self::assertTrue($target->getItem()?->equalsExact((clone $item)->setCount(64)));
		$this->tick += 8;
		$hopper->onScheduledUpdate();
		self::assertNull($source->getItem());
		self::assertSame(2, $tile->getInventory()->getItem(1)->getCount());
		self::assertSame(64, $target->getItem()?->getCount());
	}

	public function testContainerMutationWakesAnIdleHopper() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER();
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$top = $this->tiles["0:71:0"] = new TileBarrel($world, new Vector3(0, 71, 0));
		$hopper->onNearbyBlockChange();
		self::assertSame([1], $this->delays);
		++$this->tick;
		$hopper->onScheduledUpdate();
		self::assertSame([1], $this->delays);

		$top->getInventory()->setItem(0, VanillaItems::APPLE());
		self::assertSame([1, 1], $this->delays);
		++$this->tick;
		$hopper->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertSame([1, 1, 8], $this->delays);

		$tile->close();
		self::assertCount(0, $top->getInventory()->getListeners());
	}

	public function testGroundItemPartiallyCollectedIntoAvailableSpace() : void{
		$world = $this->createWorld();
		$hopper = VanillaBlocks::HOPPER();
		$hopper->position($world, 0, 70, 0);
		$tile = $this->tiles["0:70:0"] = new TileHopper($world, new Vector3(0, 70, 0));
		$tile->getInventory()->setContents([
			VanillaItems::APPLE()->setCount(63),
			VanillaItems::APPLE()->setCount(64),
			VanillaItems::APPLE()->setCount(64),
			VanillaItems::APPLE()->setCount(64),
			VanillaItems::APPLE()->setCount(64)
		]);
		$itemEntity = self::createMock(ItemEntity::class);
		(new \ReflectionProperty(Entity::class, "location"))->setValue($itemEntity, new Location(0.5, 70.7, 0.5, $world, 0, 0));
		$itemEntity->method("getWorld")->willReturn($world);
		$itemEntity->method("isAlive")->willReturn(true);
		$itemEntity->method("getBoundingBox")->willReturn(new AxisAlignedBB(0.3, 70.7, 0.3, 0.7, 70.95, 0.7));
		$itemEntity->method("getItem")->willReturn(VanillaItems::APPLE()->setCount(3));
		$itemEntity->expects(self::once())->method("setStackSize")->with(2);
		$itemEntity->expects(self::never())->method("flagForDespawn");

		self::assertTrue($hopper->onEntityInside($itemEntity));
		++$this->tick;
		$hopper->onScheduledUpdate();
		self::assertSame(64, $tile->getInventory()->getItem(0)->getCount());
	}
}
