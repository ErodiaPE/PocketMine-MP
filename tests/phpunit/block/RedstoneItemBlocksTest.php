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
use pocketmine\block\tile\ChiseledBookshelf as TileChiseledBookshelf;
use pocketmine\block\tile\Crafter as TileCrafter;
use pocketmine\block\tile\Dispenser as TileDispenser;
use pocketmine\block\tile\Dropper as TileDropper;
use pocketmine\block\tile\Tile;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\ShapelessRecipe;
use pocketmine\crafting\ShapelessRecipeType;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\entity\projectile\Arrow as ArrowEntity;
use pocketmine\entity\projectile\Egg as EggEntity;
use pocketmine\entity\projectile\Projectile;
use pocketmine\entity\projectile\Snowball as SnowballEntity;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Position;
use pocketmine\world\World;
use function array_keys;
use function array_pop;
use function usort;

final class RedstoneItemBlocksTest extends TestCase{
	private bool $outputLoaded = true;
	private int $projectileTick = 0;

	private function createProjectileWorld() : World&MockObject{
		Timings::init();
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->projectileTick);
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturnCallback(fn(Vector3 $position) : bool => $position->getFloorX() < 16 || $this->outputLoaded);
		$world->expects(self::never())->method("loadChunk");
		return $world;
	}

	private function activateProjectileDevice(World&MockObject $world, Dispenser $block, Item $item) : TileDispenser{
		$position = new Vector3(15, 70, 0);
		$tile = $block instanceof Dropper ? new TileDropper($world, $position) : new TileDispenser($world, $position);
		$world->method("getTile")->willReturn($tile);
		$tile->getInventory()->setItem(0, $item);
		$block->position($world, 15, 70, 0);
		$block->setFacing(Facing::EAST)->onRedstoneUpdate(15);
		$this->projectileTick += 4;
		$block->onScheduledUpdate();
		return $tile;
	}

	/**
	 * @param \Closure(ProjectileLaunchEvent) : void $handler
	 * @return RegisteredListener<ProjectileLaunchEvent>
	 */
	private function watchProjectileLaunch(\Closure $handler) : RegisteredListener{
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test"));
		HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class)->register($listener);
		return $listener;
	}

	public function testDispenserLaunchesNativeProjectilesThroughLaunchEvent() : void{
		$launched = [];
		$listener = $this->watchProjectileLaunch(static function(ProjectileLaunchEvent $event) use (&$launched) : void{
			$launched[] = $event->getEntity();
		});
		try{
			foreach([
				[VanillaItems::ARROW(), ArrowEntity::class],
				[VanillaItems::SNOWBALL(), SnowballEntity::class],
				[VanillaItems::EGG(), EggEntity::class]
			] as [$ammo, $entityType]){
				$world = $this->createProjectileWorld();
				$world->expects(self::once())->method("addEntity")->with(self::isInstanceOf($entityType));
				$world->expects(self::once())->method("getViewersForPosition");
				$world->expects(self::never())->method("dropItem");
				$tile = $this->activateProjectileDevice($world, VanillaBlocks::DISPENSER(), $ammo->setCount(2));
				$projectile = array_pop($launched);
				self::assertInstanceOf($entityType, $projectile);
				self::assertSame(16, $projectile->getPosition()->getFloorX());
				self::assertGreaterThan(0, $projectile->getMotion()->x);
				self::assertSame(0.0, $projectile->getMotion()->lengthSquared() - $projectile->getMotion()->x ** 2);
				self::assertTrue($tile->getInventory()->getItem(0)->equalsExact($ammo->setCount(1)));
				$projectile->close();
			}
		}finally{
			HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class)->unregister($listener);
		}
	}

	public function testCancelledLaunchRestoresAmmunitionAndClosesProjectile() : void{
		$world = $this->createProjectileWorld();
		$world->expects(self::once())->method("addEntity");
		$world->expects(self::never())->method("getViewersForPosition");
		$world->expects(self::never())->method("dropItem");
		/** @var list<Projectile> $launched */
		$launched = [];
		$listener = $this->watchProjectileLaunch(static function(ProjectileLaunchEvent $event) use (&$launched) : void{
			$launched[] = $event->getEntity();
			$event->cancel();
		});
		try{
			$ammo = VanillaItems::ARROW()->setCount(2);
			$tile = $this->activateProjectileDevice($world, VanillaBlocks::DISPENSER(), $ammo);
			self::assertCount(1, $launched);
			self::assertTrue($launched[0]->isClosed());
			self::assertTrue($tile->getInventory()->getItem(0)->equalsExact($ammo));
		}finally{
			HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class)->unregister($listener);
		}
	}

	public function testDropperEjectsArrowsAndDispenserEjectsArrowsWithUnsupportedDataIntact() : void{
		foreach([
			[VanillaBlocks::DROPPER(), VanillaItems::ARROW()],
			[VanillaBlocks::DISPENSER(), VanillaItems::ARROW()->setPotionType(PotionType::POISON)],
			[VanillaBlocks::DISPENSER(), VanillaItems::ARROW()->setCustomName("Marked arrow")]
		] as [$block, $ammo]){
			$world = $this->createProjectileWorld();
			$world->expects(self::never())->method("addEntity");
			$world->expects(self::once())->method("dropItem")->with(
				self::isInstanceOf(Vector3::class),
				self::callback(static fn(Item $item) : bool => $item->equalsExact($ammo))
			);
			$tile = $this->activateProjectileDevice($world, $block, (clone $ammo)->setCount(2));
			self::assertTrue($tile->getInventory()->getItem(0)->equalsExact($ammo));
		}
	}

	public function testDispenserKeepsAmmunitionWhenOutputChunkIsUnloaded() : void{
		$this->outputLoaded = false;
		$world = $this->createProjectileWorld();
		$world->expects(self::never())->method("addEntity");
		$world->expects(self::never())->method("dropItem");
		$ammo = VanillaItems::SNOWBALL()->setCount(2);
		$tile = $this->activateProjectileDevice($world, VanillaBlocks::DISPENSER(), $ammo);
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact($ammo));
	}

	public function testOnlyWorldSavesResumePendingPulsesAcrossServerRestarts() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$server = self::createStub(Server::class);
		$world->method("getServer")->willReturn($server);
		$tick = 0;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$pos = new Vector3(0, 0, 0);
		foreach([
			static fn() => new TileDispenser($world, $pos),
			static fn() => new TileDropper($world, $pos),
			static fn() => new TileCrafter($world, $pos)
		] as $makeTile){
			$tick = 150;
			$tile = $makeTile();
			$tile->queueRedstonePulse(4);
			$tick = 152;
			$tile->queueRedstonePulse(4);
			$save = $tile->saveNBT();
			self::assertNull($tile->getCleanedNBT()?->getTag("PMMP_RedstonePulses"));
			$tick = 3;
			$restored = $makeTile();
			$restored->readSaveData($save);
			self::assertSame(0, $restored->takeDueRedstonePulses(4));
			self::assertSame(1, $restored->takeDueRedstonePulses(5));
			self::assertSame(1, $restored->takeDueRedstonePulses(7));
			self::assertSame(0, $restored->takeDueRedstonePulses(8));
			$restored->copyDataFromItem(VanillaItems::STICK()->setCustomBlockData($save));
			self::assertSame(0, $restored->takeDueRedstonePulses(20));
		}
	}

	public function testDispenserQueuesOneActionPerRisingEdgeEvenWhenPowerFallsBeforeDueTick() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$tick = 10;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);

		$tile = new TileDispenser($world, new Vector3(0, 0, 0));
		$world->method("getTile")->willReturn($tile);
		$tile->getInventory()->setItem(0, VanillaItems::APPLE()->setCount(3));
		$world->expects(self::exactly(2))->method("dropItem")
			->with(self::isInstanceOf(Vector3::class), self::callback(static fn(Item $item) : bool => $item->equalsExact(VanillaItems::APPLE())));

		$block = VanillaBlocks::DISPENSER();
		$block->position($world, 0, 0, 0);
		$block->onRedstoneUpdate(1);
		$block->onRedstoneUpdate(15);
		$block->onRedstoneUpdate(0);
		$tick = 11;
		$block->onRedstoneUpdate(15);
		$tick = 13;
		$block->onScheduledUpdate();
		self::assertSame(3, $tile->getInventory()->getItem(0)->getCount());
		$tick = 14;
		$block->onScheduledUpdate();
		self::assertSame(2, $tile->getInventory()->getItem(0)->getCount());
		$tick = 15;
		$block->onScheduledUpdate();
		$block->onScheduledUpdate();
		self::assertSame(1, $tile->getInventory()->getItem(0)->getCount());
		$tile->close();
	}

	public function testDropperRetainsItsItemIfTargetIsFull() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnOnConsecutiveCalls(1, 5, 6, 10);
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->expects(self::never())->method("dropItem");

		$tile = new TileDropper($world, new Vector3(0, 0, 0));
		$target = new Barrel($world, new Vector3(1, 0, 0));
		$world->method("getTile")->willReturnCallback(static fn(Vector3 $pos) => $pos->x === 0 ? $tile : $target);
		$world->method("getTileAt")->willReturnCallback(static fn(int $x, int $y, int $z) : Tile => $x === 0 ? $tile : $target);
		$supply = $tile->getInventory();
		$supply->setItem(1, VanillaItems::APPLE()->setCount(2));
		$destination = $target->getInventory();
		for($slot = 0; $slot < $destination->getSize(); ++$slot){
			$destination->setItem($slot, VanillaItems::APPLE()->setCount(64));
		}
		$block = VanillaBlocks::DROPPER()->setFacing(Facing::EAST);
		$block->position($world, 0, 0, 0);
		$block->onRedstoneUpdate(15);
		$block->onScheduledUpdate();
		self::assertSame(2, $supply->getItem(1)->getCount());

		$destination->setItem(0, VanillaItems::APPLE()->setCount(63));
		$block->onRedstoneUpdate(0);
		$block->onRedstoneUpdate(15);
		$block->onScheduledUpdate();
		self::assertSame(64, $destination->getItem(0)->getCount());
		self::assertSame(1, $supply->getItem(1)->getCount());
		$tile->close();
		$target->close();
	}

	public function testCrafterInsertsOnlyIntoEnabledSlots() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$inventory = new CrafterInventory(new Position(0, 0, 0, $world));
		$inventory->setDisabledSlots(0x1fd);
		$apple = VanillaItems::APPLE()->setCount(65);
		self::assertSame(64, $inventory->getAddableItemQuantity($apple));
		$leftovers = $inventory->addItem($apple);
		self::assertCount(1, $leftovers);
		self::assertSame(1, $leftovers[0]->getCount());
		self::assertSame([1], array_keys($inventory->getContents()));
		self::assertFalse($inventory->setSlotDisabled(1, true));
	}

	public function testNativeCraftConsumesOneFromEachSlotAndReturnsRecipeByproducts() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$inventory = new CrafterInventory(new Position(0, 0, 0, $world));
		$inventory->setDisabledSlots(0b000100111);
		foreach([3, 4, 6, 7] as $slot){
			$inventory->setItem($slot, VanillaItems::HONEY_BOTTLE()->setCount(2));
		}
		$manager = CraftingManagerFromDataHelper::make(BedrockDataFiles::RECIPES);
		$results = $inventory->craftOnce($manager);
		self::assertCount(2, $results);
		usort($results, static fn(Item $a, Item $b) : int => $a->getCount() <=> $b->getCount());
		self::assertTrue(VanillaBlocks::HONEY_BLOCK()->asItem()->equalsExact($results[0]));
		self::assertTrue(VanillaItems::GLASS_BOTTLE()->setCount(4)->equalsExact($results[1]));
		$contents = $inventory->getContents();
		self::assertCount(4, $contents);
		foreach($contents as $item){
			self::assertTrue(VanillaItems::HONEY_BOTTLE()->equalsExact($item));
		}
		$inventory->setItem(8, VanillaItems::APPLE());
		self::assertSame([], $inventory->craftOnce($manager));
		self::assertCount(5, $inventory->getContents());
	}

	public function testCrafterInsertsWhatFitsAndEjectsOnlyTheRemainder() : void{
		Timings::init();
		$manager = new CraftingManager();
		$manager->registerShapelessRecipe(new ShapelessRecipe(
			[new ExactRecipeIngredient(VanillaItems::APPLE())],
			[VanillaItems::STICK()->setCount(4)],
			ShapelessRecipeType::CRAFTING
		));
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$tick = 1;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$server->method("getCraftingManager")->willReturn($manager);
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->expects(self::once())->method("dropItem")
			->with(self::isInstanceOf(Vector3::class), self::callback(static fn(Item $item) : bool => $item->equalsExact(VanillaItems::STICK()->setCount(3))));

		$tile = new TileCrafter($world, new Vector3(0, 0, 0));
		$target = new Barrel($world, new Vector3(0, 0, -1));
		$world->method("getTile")->willReturnCallback(static fn(Vector3 $pos) => $pos->z === 0 ? $tile : $target);
		$world->method("getTileAt")->willReturnCallback(static fn(int $x, int $y, int $z) : Tile => $z === 0 ? $tile : $target);
		$block = VanillaBlocks::CRAFTER();
		$block->position($world, 0, 0, 0);
		$world->method("getBlock")->willReturn($block);
		$world->expects(self::exactly(3))->method("setBlock");
		$tile->getInventory()->setItem(0, VanillaItems::APPLE()->setCount(2));
		$destination = $target->getInventory();
		for($slot = 0; $slot < $destination->getSize(); ++$slot){
			$destination->setItem($slot, VanillaItems::STICK()->setCount($slot === 0 ? 63 : 64));
		}

		$block->onRedstoneUpdate(15);
		$tick = 5;
		$block->onScheduledUpdate();
		self::assertTrue($block->isCrafting());
		self::assertSame(64, $destination->getItem(0)->getCount());
		self::assertSame(1, $tile->getInventory()->getItem(0)->getCount());
		$tick = 11;
		$block->onScheduledUpdate();
		self::assertFalse($block->isCrafting());
		$tile->close();
		$target->close();
	}

	public function testDispenserAndDropperKeepItemsWhenOutputIsUnavailable() : void{
		Timings::init();
		$devices = [
			[VanillaBlocks::DISPENSER()->setFacing(Facing::DOWN), false],
			[VanillaBlocks::DROPPER()->setFacing(Facing::EAST), true]
		];
		foreach($devices as [$block, $outputInsideWorld]){
			$world = self::createMock(World::class);
			$server = self::createStub(Server::class);
			$tick = 1;
			$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
			$world->method("getServer")->willReturn($server);
			$world->method("isLoaded")->willReturn(true);
			$world->method("isInWorld")->willReturn($outputInsideWorld);
			$outputChecks = 0;
			$world->method("isInLoadedTerrain")->willReturnCallback(static function(Vector3 $position) use (&$outputChecks) : bool{
				if($position->getFloorX() === 0 && $position->getFloorY() === 0 && $position->getFloorZ() === 0){
					return true;
				}
				++$outputChecks;
				return false;
			});
			$world->expects(self::never())->method("getTileAt");
			$world->expects(self::never())->method("loadChunk");
			$world->expects(self::never())->method("dropItem");
			$tile = $block instanceof Dropper ? new TileDropper($world, Vector3::zero()) : new TileDispenser($world, Vector3::zero());
			$world->method("getTile")->willReturn($tile);
			$tile->getInventory()->setItem(0, VanillaItems::APPLE());
			$block->position($world, 0, 0, 0);

			$block->onRedstoneUpdate(15);
			$tick = 5;
			$block->onScheduledUpdate();
			self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
			self::assertSame($outputInsideWorld ? 1 : 0, $outputChecks);
			$tile->close();
		}
	}

	public function testDropperCannotInsertAnAppleIntoAChiseledBookshelf() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$tick = 1;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->expects(self::never())->method("dropItem");
		$tile = new TileDropper($world, Vector3::zero());
		$target = new TileChiseledBookshelf($world, new Vector3(1, 0, 0));
		$world->method("getTile")->willReturn($tile);
		$world->method("getTileAt")->with(1, 0, 0)->willReturn($target);
		$tile->getInventory()->setItem(0, VanillaItems::APPLE());
		$block = VanillaBlocks::DROPPER()->setFacing(Facing::EAST);
		$block->position($world, 0, 0, 0);

		$block->onRedstoneUpdate(15);
		$tick = 5;
		$block->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertSame([], $target->getInventory()->getContents());
	}

	public function testCrafterKeepsIngredientsWhenItsOutputChunkIsUnloaded() : void{
		Timings::init();
		$world = self::createMock(World::class);
		$server = self::createMock(Server::class);
		$tick = 1;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$server->expects(self::never())->method("getCraftingManager");
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(false);
		$world->expects(self::never())->method("getTileAt");
		$world->expects(self::never())->method("loadChunk");
		$world->expects(self::never())->method("dropItem");
		$tile = new TileCrafter($world, Vector3::zero());
		$world->method("getTile")->willReturn($tile);
		$tile->getInventory()->setItem(0, VanillaItems::APPLE());
		$block = VanillaBlocks::CRAFTER();
		$block->position($world, 0, 0, 0);

		$block->onRedstoneUpdate(15);
		$tick = 5;
		$block->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()));
		self::assertFalse($block->isCrafting());
	}

	public function testCrafterDropsResultAtSourceIfListenerUnloadsOutputChunkDuringCraft() : void{
		Timings::init();
		$manager = new CraftingManager();
		$manager->registerShapelessRecipe(new ShapelessRecipe(
			[new ExactRecipeIngredient(VanillaItems::APPLE())],
			[VanillaItems::STICK()->setCount(4)],
			ShapelessRecipeType::CRAFTING
		));
		$world = self::createMock(World::class);
		$server = self::createStub(Server::class);
		$tick = 1;
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$server->method("getCraftingManager")->willReturn($manager);
		$world->method("getServer")->willReturn($server);
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturnCallback(fn(Vector3 $position) : bool => $position->getFloorZ() >= 0 || $this->outputLoaded);
		$world->expects(self::never())->method("getTileAt");
		$world->expects(self::never())->method("loadChunk");
		$world->expects(self::once())->method("dropItem")
			->with(new Vector3(0.5, 0.5, 0.5), self::callback(static fn(Item $item) : bool => $item->equalsExact(VanillaItems::STICK()->setCount(4))));
		$tile = new TileCrafter($world, Vector3::zero());
		$world->method("getTile")->willReturn($tile);
		$tile->getInventory()->setItem(0, VanillaItems::APPLE());
		$tile->getInventory()->getListeners()->add(CallbackInventoryListener::onAnyChange(function(Inventory $inventory) : void{
			$this->outputLoaded = false;
		}));
		$block = VanillaBlocks::CRAFTER();
		$block->position($world, 0, 0, 0);
		$world->method("getBlock")->willReturn($block);

		$block->onRedstoneUpdate(15);
		$tick = 5;
		$block->onScheduledUpdate();
		self::assertTrue($tile->getInventory()->getItem(0)->isNull());
	}
}
