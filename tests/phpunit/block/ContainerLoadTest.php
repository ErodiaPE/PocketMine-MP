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
use pocketmine\block\tile\Barrel;
use pocketmine\block\tile\Chest;
use pocketmine\block\tile\Container;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class ContainerLoadTest extends TestCase{
	public function testEmptyListRespectsLocksAndClearsPreviousItems() : void{
		Timings::init();
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["removeTile", "getDisplayName"])->getMock();
		$empty = CompoundTag::create()->setTag(Container::TAG_ITEMS, new ListTag([], NBT::TAG_Compound))->setString(Container::TAG_LOCK, "key");
		foreach([new Chest($world, new Vector3(0, 0, 0)), new Barrel($world, new Vector3(0, 0, 0))] as $tile){
			$tile->readSaveData($empty);
			self::assertTrue($tile->canOpenWith("key"));
			self::assertFalse($tile->canOpenWith("wrong"));
			$inventory = $tile->getRealInventory();
			$inventory->setItem(26, VanillaItems::APPLE());
			$tile->readSaveData(CompoundTag::create()->setString(Container::TAG_ITEMS, "invalid"));
			self::assertFalse($inventory->getItem(26)->isNull());
			$tile->readSaveData($empty);
			self::assertSame([], $inventory->getContents());
			$tile->close();
		}
	}
}
