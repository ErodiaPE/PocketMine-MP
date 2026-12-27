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
use pocketmine\block\tile\ChiseledBookshelf as TileChiseledBookshelf;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Shelf as TileShelf;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\PlayerStubTrait;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class ShelfTest extends TestCase{
	use PlayerStubTrait;

	public function testFacingMapsClicksToSlotsInViewerOrder() : void{
		$shelf = VanillaBlocks::OAK_SHELF();
		foreach([Facing::SOUTH, Facing::WEST, Facing::NORTH, Facing::EAST] as $face){
			$shelf->setFacing($face);
			$left = match($face){
				Facing::SOUTH => new Vector3(0, 0.5, 1),
				Facing::WEST => new Vector3(0, 0.5, 0),
				Facing::NORTH => new Vector3(1, 0.5, 0),
				Facing::EAST => new Vector3(1, 0.5, 1)
			};
			self::assertSame(0, $shelf->getSlotAt($left));
			self::assertSame(1, $shelf->getSlotAt(new Vector3(0.5, 0.5, 0.5)));
			self::assertSame(2, $shelf->getSlotAt(new Vector3(1 - $left->x, 0.5, 1 - $left->z)));
		}
	}

	public function testShelfAndBookshelfKeepEmptySlotsAndLock() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		foreach([fn() => new TileShelf($world, Vector3::zero()), fn() => new TileChiseledBookshelf($world, Vector3::zero())] as $create){
			$tile = $create();
			$tile->readSaveData(CompoundTag::create()->setString(Container::TAG_LOCK, "key"));
			$last = $tile->getInventory()->getSize() - 1;
			$book = VanillaItems::BOOK()->setCustomName("Test");
			$tile->getInventory()->setItem($last, $book);
			$saved = $tile->saveNBT();
			self::assertCount($last + 1, $saved->getListTag(Container::TAG_ITEMS, CompoundTag::class) ?? []);
			$copy = $create();
			$copy->readSaveData($saved);
			self::assertTrue($copy->getInventory()->getItem($last)->equalsExact($book));
			self::assertTrue($copy->getInventory()->isSlotEmpty(0));
			self::assertTrue($copy->canOpenWith("key"));
			self::assertFalse($copy->canOpenWith("other"));
			$tile->close();
			$copy->close();
		}
	}

	public function testPoweredShelvesExchangeRightmostHotbarSlots() : void{
		Timings::init();
		$player = self::createPlayerStub();
		$hotbar = new PlayerInventory($player);
		$player->method("getInventory")->willReturn($hotbar);
		foreach([1, 2, 3] as $size){
			$world = self::createStub(World::class);
			$world->method("isLoaded")->willReturn(true);
			$shelves = [];
			$tiles = [];
			for($i = 0; $i < $size; ++$i){
				$shelf = VanillaBlocks::OAK_SHELF()->setFacing(Facing::SOUTH)->setPowered(true);
				$shelf->position($world, $i, 0, 0);
				$shelves[$i] = $shelf;
				$tiles[$i] = new TileShelf($world, new Vector3($i, 0, 0));
				$tiles[$i]->getInventory()->setItem(0, VanillaItems::DIAMOND()->setCount($i + 1));
			}
			$world->method("getBlockAt")->willReturnCallback(fn(int $x) => $shelves[$x] ?? VanillaBlocks::AIR());
			$world->method("getTile")->willReturnCallback(fn(Vector3 $pos) => $tiles[$pos->getFloorX()]);
			for($slot = 0; $slot < 9; ++$slot){
				$hotbar->setItem($slot, VanillaItems::APPLE()->setCount($slot + 1));
			}
			//Click the right-hand shelf even when the exchange starts to its left.
			self::assertTrue($shelves[$size - 1]->onInteract($hotbar->getItemInHand(), Facing::SOUTH, Vector3::zero(), $player));
			$start = 9 - 3 * $size;
			for($slot = 0; $slot < $start; ++$slot){
				self::assertTrue($hotbar->getItem($slot)->equalsExact(VanillaItems::APPLE()->setCount($slot + 1)));
			}
			foreach($tiles as $i => $tile){
				self::assertTrue($hotbar->getItem($start)->equalsExact(VanillaItems::DIAMOND()->setCount($i + 1)));
				self::assertTrue($hotbar->isSlotEmpty($start + 1));
				self::assertTrue($hotbar->isSlotEmpty($start + 2));
				for($slot = 0; $slot < 3; ++$slot){
					self::assertTrue($tile->getInventory()->getItem($slot)->equalsExact(VanillaItems::APPLE()->setCount(++$start)));
				}
				$tile->close();
			}
		}
	}
}
