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
use PHPUnit\Framework\TestCase;
use pocketmine\block\tile\Barrel as TileBarrel;
use pocketmine\block\tile\Chest as TileChest;
use pocketmine\block\tile\Hopper as TileHopper;
use pocketmine\block\tile\Tile;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\utils\Utils;
use pocketmine\world\World;
use function array_fill;
use function array_reverse;
use const PHP_INT_MAX;

final class HopperChainTest extends TestCase{

	private const Y = 70;

	private World $world;
	private int $tick = 100;
	/** @var array<string, Tile> */
	private array $tiles = [];
	/** @var array<string, Hopper> */
	private array $hoppers = [];
	/** @var array<string, int> */
	private array $scheduledUpdates = [];

	protected function setUp() : void{
		Timings::init();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->tick);

		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isInLoadedTerrain")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		$world->method("getTileAt")->willReturnCallback(fn(int $x, int $y, int $z) : ?Tile => $this->tiles["$x:$y:$z"] ?? null);
		$world->method("getBlockAt")->willReturnCallback(function(int $x, int $y, int $z) use ($world) : Block{
			$block = $this->hoppers["$x:$y:$z"] ?? VanillaBlocks::AIR();
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("scheduleDelayedBlockUpdate")->willReturnCallback(function(Vector3 $position, int $delay) : void{
			$key = "{$position->getFloorX()}:{$position->getFloorY()}:{$position->getFloorZ()}";
			$due = $this->tick + $delay;
			if(($this->scheduledUpdates[$key] ?? PHP_INT_MAX) > $due){
				$this->scheduledUpdates[$key] = $due;
			}
		});
		$world->method("dropItem")->willReturnCallback(static function() : never{
			self::fail("A hopper dropped an item");
		});
		$this->world = $world;
	}

	protected function tearDown() : void{
		foreach($this->tiles as $tile){
			$tile->close();
		}
	}

	private function addHopper(int $x, int $z, int $facing) : TileHopper{
		$y = self::Y;
		$hopper = VanillaBlocks::HOPPER()->setFacing($facing);
		$hopper->position($this->world, $x, $y, $z);
		$this->hoppers["$x:$y:$z"] = $hopper;
		return $this->tiles["$x:$y:$z"] = new TileHopper($this->world, new Vector3($x, $y, $z));
	}

	private function advanceTo(int $endTick, bool $receiverFirst = false) : void{
		$hoppers = $receiverFirst ? array_reverse($this->hoppers, true) : $this->hoppers;
		while($this->tick < $endTick){
			++$this->tick;
			foreach(Utils::stringifyKeys($hoppers) as $key => $hopper){
				if(($this->scheduledUpdates[$key] ?? PHP_INT_MAX) <= $this->tick){
					unset($this->scheduledUpdates[$key]);
					$hopper->onScheduledUpdate();
				}
			}
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function updateOrders() : iterable{
		yield "sender first" => [false];
		yield "receiver first" => [true];
	}

	#[DataProvider("updateOrders")]
	public function testPoweredHorizontalChainHonoursReceiverCooldown(bool $receiverFirst) : void{
		$sender = $this->addHopper(0, 0, Facing::EAST)->getInventory();
		$firstReceiver = $this->addHopper(1, 0, Facing::EAST)->getInventory();
		$lastReceiver = $this->addHopper(2, 0, Facing::EAST)->getInventory();
		$y = self::Y;
		$barrel = $this->tiles["3:$y:0"] = new TileBarrel($this->world, new Vector3(3, $y, 0));

		foreach($this->hoppers as $hopper){
			$this->world->scheduleDelayedBlockUpdate($hopper->getPosition(), 1);
			$hopper->setPowered(true);
		}
		$apple = VanillaItems::APPLE();
		$sender->setItem(0, $apple);

		$this->advanceTo(101, $receiverFirst);
		self::assertSame([], $sender->getContents());
		self::assertTrue($firstReceiver->getItem(0)->equalsExact($apple));
		self::assertSame([], $lastReceiver->getContents());

		$this->advanceTo(108, $receiverFirst);
		self::assertTrue($firstReceiver->getItem(0)->equalsExact($apple));
		self::assertSame([], $lastReceiver->getContents());

		$this->advanceTo(109, $receiverFirst);
		self::assertSame([], $firstReceiver->getContents());
		self::assertTrue($lastReceiver->getItem(0)->equalsExact($apple));
		self::assertSame([], $barrel->getInventory()->getContents());

		$this->advanceTo(116, $receiverFirst);
		self::assertTrue($lastReceiver->getItem(0)->equalsExact($apple));
		self::assertSame([], $barrel->getInventory()->getContents());

		$this->advanceTo(117, $receiverFirst);
		self::assertSame([], $lastReceiver->getContents());
		self::assertTrue($barrel->getInventory()->getItem(0)->equalsExact($apple));
	}

	public function testSimultaneousWakeupsSpreadOverOneCooldownWithoutRescheduling() : void{
		$groups = [];
		for($x = 0; $x < 512; ++$x){
			$hopper = $this->addHopper($x, 0, Facing::DOWN);
			$hopper->scheduleTransfer();
			$hopper->scheduleTransfer();
			$due = $this->scheduledUpdates["$x:70:0"];
			$groups[$due] = ($groups[$due] ?? 0) + 1;
		}
		self::assertSame(array_fill(101, 8, 64), $groups);
		$this->advanceTo(108);
		self::assertSame([], $this->scheduledUpdates);
	}

	public function testCooldownSurvivesSavingAndReloading() : void{
		$hopper = $this->addHopper(0, 0, Facing::EAST);
		$hopper->getInventory()->setItem(0, VanillaItems::APPLE()->setCustomName("saved"));
		$hopper->startTransferCooldown();
		$this->tick += 3;
		$nbt = $hopper->saveNBT();
		self::assertSame(5, $nbt->getInt("TransferCooldown"));
		$hopper->close();
		$this->scheduledUpdates = [];

		$this->tick += 100;
		$receiver = $this->addHopper(1, 0, Facing::DOWN);
		$reloaded = $this->addHopper(0, 0, Facing::EAST);
		$reloaded->readSaveData($nbt);
		$reloaded->scheduleTransfer();
		$this->advanceTo(207);
		self::assertTrue($receiver->getInventory()->isEmpty());
		$this->advanceTo(208);
		self::assertTrue($receiver->getInventory()->getItem(0)->equalsExact(VanillaItems::APPLE()->setCustomName("saved")));
		self::assertTrue($reloaded->getInventory()->isEmpty());
	}

	public function testLoopConservesCountsAndNbtOver128Ticks() : void{
		$inventories = [
			$this->addHopper(0, 0, Facing::EAST)->getInventory(),
			$this->addHopper(1, 0, Facing::SOUTH)->getInventory(),
			$this->addHopper(1, 1, Facing::WEST)->getInventory(),
			$this->addHopper(0, 1, Facing::NORTH)->getInventory()
		];
		$red = VanillaItems::APPLE()->setNamedTag(CompoundTag::create()->setString("colour", "red"))->setCount(3);
		$green = VanillaItems::APPLE()->setNamedTag(CompoundTag::create()->setString("colour", "green"))->setCount(5);
		$inventories[0]->setContents([$red, $green]);
		$visitedByRed = $visitedByGreen = [];

		for($tick = 101; $tick <= 228; ++$tick){
			$this->advanceTo($tick);
			$redCount = $greenCount = 0;
			foreach($inventories as $index => $inventory){
				foreach($inventory->getContents() as $stack){
					if($stack->equals($red)){
						$redCount += $stack->getCount();
						$visitedByRed[$index] = true;
					}else{
						self::assertTrue($stack->equals($green), "Unexpected item or NBT at tick $tick");
						$greenCount += $stack->getCount();
						$visitedByGreen[$index] = true;
					}
				}
			}
			self::assertSame(3, $redCount, "Red apples at tick $tick");
			self::assertSame(5, $greenCount, "Green apples at tick $tick");
		}
		self::assertCount(4, $visitedByRed);
		self::assertArrayHasKey(1, $visitedByGreen);
	}

	public function testBlockedHopperSleepsUntilAnIncompatibleSlotIsFreed() : void{
		$sender = $this->addHopper(0, 0, Facing::EAST)->getInventory();
		$receiver = $this->addHopper(1, 0, Facing::EAST)->getInventory();
		$apple = VanillaItems::APPLE()->setCustomName("To transfer");
		$incompatible = VanillaItems::APPLE()->setCustomName("Keep in place")->setCount(63);
		$potatoes = VanillaItems::POTATO()->setCount(64);

		$receiver->setContents([$incompatible, $potatoes, $potatoes, $potatoes, $potatoes]);
		$sender->setItem(0, $apple);

		$this->advanceTo(101);
		self::assertSame([], $this->scheduledUpdates);
		$this->advanceTo(201);
		self::assertTrue($sender->getItem(0)->equalsExact($apple));
		self::assertTrue($receiver->getItem(0)->equalsExact($incompatible));
		for($slot = 1; $slot < $receiver->getSize(); ++$slot){
			self::assertTrue($receiver->getItem($slot)->equalsExact($potatoes));
		}

		$receiver->clear(4);
		$this->advanceTo(202);
		self::assertSame([], $sender->getContents());
		self::assertTrue($receiver->getItem(4)->equalsExact($apple));
		self::assertTrue($receiver->getItem(0)->equalsExact($incompatible));
	}

	public function testOpeningSpaceInFarHalfOfDoubleChestWakesHopper() : void{
		$sender = $this->addHopper(0, 0, Facing::EAST)->getInventory();
		$y = self::Y;
		$near = $this->tiles["1:$y:0"] = new TileChest($this->world, new Vector3(1, $y, 0));
		$far = $this->tiles["1:$y:1"] = new TileChest($this->world, new Vector3(1, $y, 1));
		self::assertTrue($near->pairWith($far));
		$potatoes = VanillaItems::POTATO()->setCount(64);
		foreach([$near->getRealInventory(), $far->getRealInventory()] as $inventory){
			$inventory->setContents(array_fill(0, $inventory->getSize(), $potatoes));
		}
		$apple = VanillaItems::APPLE();
		$sender->setItem(0, $apple);

		$this->advanceTo(101);
		self::assertSame([], $this->scheduledUpdates);
		self::assertTrue($sender->getItem(0)->equalsExact($apple));

		$far->getRealInventory()->clear(0);
		$this->advanceTo(102);
		self::assertSame([], $sender->getContents());
		self::assertTrue($far->getRealInventory()->getItem(0)->equalsExact($apple));
		self::assertTrue($near->getRealInventory()->getItem(0)->equalsExact($potatoes));
	}
}
