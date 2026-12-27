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
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\tile\Dispenser as TileDispenser;
use pocketmine\entity\object\PrimedTNT;
use pocketmine\entity\projectile\Arrow;
use pocketmine\entity\projectile\SplashPotion;
use pocketmine\event\block\BlockDispenseEvent;
use pocketmine\event\entity\ProjectileLaunchEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\PlayerStubTrait;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\Dimension;
use pocketmine\world\World;

final class DispenserTest extends TestCase{
	use PlayerStubTrait;

	private World&MockObject $world;
	private TileDispenser $tile;
	private Dispenser $block;
	private Dispenser $currentBlock;
	private Player $operator;
	private Server&Stub $server;
	private Block $target;
	private bool $destinationLoaded = true;
	private bool $destinationLocked = false;

	protected function setUp() : void{
		Timings::init();
		$this->world = self::createMock(World::class);
		$this->server = self::createStub(Server::class);
		$this->world->method("getServer")->willReturn($this->server);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("isInWorld")->willReturn(true);
		$this->world->method("isInLoadedTerrain")->willReturnCallback(fn(Vector3 $position) : bool => $position->getFloorX() < 16 || $this->destinationLoaded);

		$this->tile = new TileDispenser($this->world, new Vector3(15, 70, 0));
		$this->world->method("getTile")->willReturn($this->tile);
		$this->block = VanillaBlocks::DISPENSER()->setFacing(Facing::EAST);
		$this->block->position($this->world, 15, 70, 0);
		$this->currentBlock = clone $this->block;
		$this->target = VanillaBlocks::AIR();
		$this->target->position($this->world, 16, 70, 0);
		$this->world->method("getBlock")->willReturnCallback(fn(Vector3 $position) : Block => $position->getFloorX() === 15 ? $this->currentBlock : $this->target);
		$operator = self::createPlayerStub();
		$operator->method("isSneakPressed")->willReturn(true);
		$this->operator = $operator;
	}

	private function activate() : void{
		self::assertTrue($this->block->onInteract(VanillaItems::AIR(), Facing::UP, Vector3::zero(), $this->operator));
		self::assertFalse($this->tile->isDispensing());
	}

	public function testManualActivationEmptiesAndRefillsWaterBucket() : void{
		$this->world->expects(self::never())->method("scheduleDelayedBlockUpdate");
		$this->world->method("getDimension")->willReturn(Dimension::OVERWORLD);
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::exactly(2))->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			self::assertSame(16, $position->getFloorX());
			$this->target = $block;
			$this->target->position($this->world, 16, 70, 0);
		});

		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$this->activate();
		self::assertSame(BlockTypeIds::WATER, $this->target->getTypeId());
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BUCKET()));

		$inventory->setItem(0, VanillaItems::BUCKET()->setCount(16));
		$this->activate();
		self::assertSame(BlockTypeIds::AIR, $this->target->getTypeId());
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BUCKET()->setCount(15)));
		self::assertTrue($inventory->getItem(1)->equalsExact(VanillaItems::WATER_BUCKET()));
	}

	public function testDispenserPromotesFlowingWaterInAWallAndThenDrainsIt() : void{
		$this->target = VanillaBlocks::COBBLESTONE_WALL();
		$this->target->position($this->world, 16, 70, 0);
		$this->world->method("getDimension")->willReturn(Dimension::OVERWORLD);
		$this->world->expects(self::never())->method("setBlock");
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::exactly(2))->method("getWaterloggingAt")->with(16, 70, 0)
			->willReturn(VanillaBlocks::WATER()->setDecay(3), VanillaBlocks::WATER());
		$changes = [];
		$this->world->expects(self::exactly(2))->method("setWaterloggingAt")->with(16, 70, 0, self::anything())
			->willReturnCallback(static function(int $x, int $y, int $z, ?Water $water) use (&$changes) : bool{
				$changes[] = $water?->isSource();
				return true;
			});
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$this->activate();
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BUCKET()));
		$this->activate();
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::WATER_BUCKET()));
		self::assertSame([true, null], $changes);
	}

	public function testManualActivationEmptiesAndRefillsPowderSnowBucket() : void{
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::exactly(2))->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			self::assertSame(16, $position->getFloorX());
			$this->target = $block;
			$this->target->position($this->world, 16, 70, 0);
		});

		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::POWDER_SNOW_BUCKET());
		$this->activate();
		self::assertInstanceOf(PowderSnow::class, $this->target);
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BUCKET()));

		$this->activate();
		self::assertInstanceOf(Air::class, $this->target);
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::POWDER_SNOW_BUCKET()));
	}

	public function testLockedDestinationDefersAllDuePulsesAndKeepsLaterPulses() : void{
		$tick = 100;
		$this->server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$this->world->method("isChunkLocked")->willReturnCallback(fn(int $x, int $z) : bool => $this->destinationLocked && $x === 1);
		$this->destinationLocked = true;
		$this->world->expects(self::exactly(6))->method("scheduleDelayedBlockUpdate");
		$this->world->expects(self::exactly(3))->method("dropItem");
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::APPLE()->setCount(4));
		$this->tile->queueRedstonePulse(1);
		$this->tile->queueRedstonePulse(1);
		$this->tile->queueRedstonePulse(4);
		$tick = 101;
		$this->block->onScheduledUpdate();
		self::assertSame(4, $inventory->getItem(0)->getCount());

		$this->destinationLocked = false;
		$tick = 102;
		$this->block->onScheduledUpdate();
		self::assertSame(2, $inventory->getItem(0)->getCount());

		$tick = 104;
		$this->block->onScheduledUpdate();
		self::assertSame(1, $inventory->getItem(0)->getCount());
	}

	public function testBucketByproductIsEjectedExactlyOnceIfInventoryIsFull() : void{
		$this->target = VanillaBlocks::LAVA();
		$this->target->position($this->world, 16, 70, 0);
		$this->world->expects(self::once())->method("setBlock");
		$this->world->expects(self::once())->method("dropItem")
			->with(self::isInstanceOf(Vector3::class), self::callback(static fn(Item $item) : bool => $item->equalsExact(VanillaItems::LAVA_BUCKET())));
		$inventory = $this->tile->getInventory();
		for($slot = 0; $slot < $inventory->getSize(); ++$slot){
			$inventory->setItem($slot, VanillaItems::BUCKET()->setCount(16));
		}

		$this->activate();
		$remaining = 0;
		foreach($inventory->getContents() as $stack){
			self::assertTrue($stack->canStackWith(VanillaItems::BUCKET()));
			$remaining += $stack->getCount();
		}
		self::assertSame($inventory->getSize() * 16 - 1, $remaining);
	}

	public function testLockedDestinationDoesNotConsumeTheBucket() : void{
		$this->world->method("isChunkLocked")->willReturnCallback(static fn(int $x, int $z) : bool => $x === 1);
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::never())->method("setBlock");
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());

		$this->activate();
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::WATER_BUCKET()));
	}

	public function testItemIsRestoredWhenListenerUnloadsDestinationAfterDebit() : void{
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::never())->method("setBlock");
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$inventory->getListeners()->add(CallbackInventoryListener::onAnyChange(function(Inventory $inventory) : void{
			$this->destinationLoaded = false;
		}));

		$this->activate();
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::WATER_BUCKET()));
	}

	public function testLavaBucketPlacesLavaAndReturnsAnEmptyBucket() : void{
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::once())->method("setBlock")
			->with(self::isInstanceOf(Vector3::class), self::isInstanceOf(Lava::class));
		$this->tile->getInventory()->setItem(0, VanillaItems::LAVA_BUCKET());

		$this->activate();
		self::assertTrue($this->tile->getInventory()->getItem(0)->equalsExact(VanillaItems::BUCKET()));
	}

	public function testWaterEvaporatesInTheNether() : void{
		$this->world->method("getDimension")->willReturn(Dimension::NETHER);
		$this->world->expects(self::never())->method("setBlock");
		$this->world->expects(self::never())->method("dropItem");
		$this->tile->getInventory()->setItem(0, VanillaItems::WATER_BUCKET());

		$this->activate();
		self::assertTrue($this->tile->getInventory()->getItem(0)->equalsExact(VanillaItems::BUCKET()));
	}

	public function testManualActivationDoesNotReplaceNormalInventoryWindow() : void{
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::APPLE());
		$this->world->expects(self::never())->method("dropItem");

		$player = self::createPlayerStub();
		$opened = false;
		$player->method("setCurrentWindow")->willReturnCallback(static function(Inventory $window) use (&$opened, $inventory) : bool{
			self::assertSame($inventory, $window);
			$opened = true;
			return true;
		});
		self::assertTrue($this->block->onInteract(VanillaItems::AIR(), Facing::UP, Vector3::zero(), $player));
		self::assertTrue($opened);
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()));
	}

	public function testFertilizerReusesCropInteractionAndPreservesUnusedBoneMeal() : void{
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::once())->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			self::assertInstanceOf(Crops::class, $block);
			self::assertGreaterThan(0, $block->getAge());
		});
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::BONE_MEAL()->setCount(2));
		$this->activate();
		self::assertSame(2, $inventory->getItem(0)->getCount());

		$this->target = VanillaBlocks::WHEAT();
		$this->target->position($this->world, 16, 70, 0);
		$this->activate();
		self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BONE_MEAL()));
	}

	public function testFertilizerCannotPressButtonsOrHarvestBerries() : void{
		$this->world->expects(self::never())->method("dropItem");
		$this->world->expects(self::never())->method("setBlock");
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::BONE_MEAL());
		foreach([VanillaBlocks::OAK_BUTTON(), VanillaBlocks::CAVE_VINES()->setBerries(true), VanillaBlocks::SWEET_BERRY_BUSH()->setAge(3)] as $target){
			$this->target = $target;
			$target->position($this->world, 16, 70, 0);
			$this->activate();
			self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::BONE_MEAL()));
		}
	}

	public function testTntSpawnsWithoutChangingTheTargetBlock() : void{
		$tnt = null;
		$this->world->expects(self::once())->method("addEntity")->willReturnCallback(static function(PrimedTNT $entity) use (&$tnt) : void{
			$tnt = $entity;
		});
		$this->world->expects(self::never())->method("setBlock");
		$this->world->expects(self::never())->method("dropItem");
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaBlocks::TNT()->setWorksUnderwater(true)->asItem());

		$this->activate();
		self::assertInstanceOf(PrimedTNT::class, $tnt);
		self::assertTrue($tnt->worksUnderwater());
		self::assertSame(16, $tnt->getPosition()->getFloorX());
		self::assertTrue($inventory->isSlotEmpty(0));
		$tnt->close();
	}

	public function testEquipmentPreservesItemDataAndDoesNotReplaceArmor() : void{
		$player = self::createPlayerStub();
		(new \ReflectionProperty(Player::class, "closed"))->setValue($player, false);
		$armor = new ArmorInventory($player);
		$player->method("getArmorInventory")->willReturn($armor);
		$player->method("isAlive")->willReturn(true);
		$player->method("getWorld")->willReturn($this->world);
		$player->method("getBoundingBox")->willReturn(AxisAlignedBB::one()->offset(16, 70, 0));
		$this->world->method("getNearbyEntities")->willReturn([$player]);
		$this->world->expects(self::once())->method("dropItem");
		try{
			$inventory = $this->tile->getInventory();
			$helmet = VanillaItems::IRON_HELMET()->setCustomName("Marked helmet");
			$inventory->setItem(0, $helmet);
			$this->activate();
			self::assertTrue($armor->getHelmet()->equalsExact($helmet));
			self::assertTrue($inventory->isSlotEmpty(0));

			$inventory->setItem(0, VanillaItems::GOLDEN_HELMET());
			$this->activate();
			self::assertTrue($armor->getHelmet()->equalsExact($helmet));
			self::assertTrue($inventory->isSlotEmpty(0));
		}finally{
			(new \ReflectionProperty(Player::class, "closed"))->setValue($player, true);
		}
	}

	public function testProjectilesPreservePotionTypeAndLingeringFlag() : void{
		$projectiles = [];
		$listener = new RegisteredListener(
			static function(ProjectileLaunchEvent $event) use (&$projectiles) : void{
				$projectiles[] = $event->getEntity();
			}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$list = HandlerListManager::global()->getListFor(ProjectileLaunchEvent::class);
		$list->register($listener);
		try{
			$this->world->expects(self::never())->method("dropItem");
			$inventory = $this->tile->getInventory();
			$inventory->setItem(0, VanillaItems::SPLASH_POTION()->setType(PotionType::POISON));
			$this->activate();
			$inventory->setItem(0, VanillaItems::LINGERING_POTION()->setType(PotionType::SLOWNESS));
			$this->activate();
			$inventory->setItem(0, VanillaItems::ARROW()->setPotionType(PotionType::POISON));
			$this->activate();

			self::assertCount(3, $projectiles);
			self::assertInstanceOf(SplashPotion::class, $projectiles[0]);
			self::assertSame(PotionType::POISON, $projectiles[0]->getPotionType());
			self::assertFalse($projectiles[0]->willLinger());
			self::assertInstanceOf(SplashPotion::class, $projectiles[1]);
			self::assertSame(PotionType::SLOWNESS, $projectiles[1]->getPotionType());
			self::assertTrue($projectiles[1]->willLinger());
			self::assertInstanceOf(Arrow::class, $projectiles[2]);
			self::assertSame(PotionType::POISON, $projectiles[2]->getPotionType());
		}finally{
			$list->unregister($listener);
			foreach($projectiles as $projectile){
				$projectile->close();
			}
		}
	}

	public function testDispenseEventCanCancelAndCannotUseAnItemTwice() : void{
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$listener = new RegisteredListener(
			function(BlockDispenseEvent $event) : void{
				self::assertSame($this->operator, $event->getPlayer());
				self::assertSame(16, $event->getDestination()->getFloorX());
				self::assertTrue($event->getItem()->equalsExact(VanillaItems::WATER_BUCKET()));
				self::assertTrue($this->tile->isDispensing());
				$this->block->onInteract(VanillaItems::AIR(), Facing::UP, Vector3::zero(), $this->operator);
				$event->cancel();
			}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$list = HandlerListManager::global()->getListFor(BlockDispenseEvent::class);
		$list->register($listener);
		try{
			$this->world->expects(self::never())->method("setBlock");
			$this->world->expects(self::never())->method("dropItem");
			$this->activate();
			self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::WATER_BUCKET()));
		}finally{
			$list->unregister($listener);
		}
	}

	public function testDispenseEventDoesNotOverwriteAnEditedSlot() : void{
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$listener = new RegisteredListener(
			static function(BlockDispenseEvent $event) use ($inventory) : void{
				$inventory->setItem(0, VanillaItems::APPLE());
			}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$list = HandlerListManager::global()->getListFor(BlockDispenseEvent::class);
		$list->register($listener);
		try{
			$this->world->expects(self::never())->method("setBlock");
			$this->world->expects(self::never())->method("dropItem");
			$this->activate();
			self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::APPLE()));
		}finally{
			$list->unregister($listener);
		}
	}

	public function testDispenseEventCanChangeFacingWithoutDispensingInTheOldDirection() : void{
		$inventory = $this->tile->getInventory();
		$inventory->setItem(0, VanillaItems::WATER_BUCKET());
		$listener = new RegisteredListener(
			function(BlockDispenseEvent $event) : void{
				$this->currentBlock = (clone $this->currentBlock)->setFacing(Facing::WEST);
			}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("test")
		);
		$list = HandlerListManager::global()->getListFor(BlockDispenseEvent::class);
		$list->register($listener);
		try{
			$this->world->expects(self::never())->method("setBlock");
			$this->world->expects(self::never())->method("dropItem");
			$this->activate();
			self::assertTrue($inventory->getItem(0)->equalsExact(VanillaItems::WATER_BUCKET()));
		}finally{
			$list->unregister($listener);
		}
	}
}
