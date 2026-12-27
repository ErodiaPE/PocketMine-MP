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
use pocketmine\block\tile\DecoratedPot;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class DecoratedPotTest extends TestCase{
	public function testBreakingDecoratedPotPreservesEachFace() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$tile = new DecoratedPot($world, new Vector3(0, 0, 0));
		$world->method("getTile")->willReturn($tile);
		$pot = VanillaBlocks::DECORATED_POT();
		$pot->position($world, 0, 0, 0);
		$tool = VanillaItems::WOODEN_PICKAXE();
		self::assertTrue(VanillaItems::BRICK()->setCount(4)->equalsExact($pot->getDrops($tool)[0]));
		$faces = new ListTag([
			new StringTag("minecraft:angler_pottery_sherd"),
			new StringTag("minecraft:brick"),
			new StringTag("minecraft:archer_pottery_sherd"),
			new StringTag("minecraft:angler_pottery_sherd")
		]);
		$data = CompoundTag::create()->setTag(DecoratedPot::TAG_SHERDS, $faces);
		$tile->readSaveData($data);
		$tile->setItem(VanillaItems::APPLE());
		$drops = $pot->getDrops($tool);
		self::assertCount(4, $drops);
		foreach([VanillaItems::ANGLER_POTTERY_SHERD(), VanillaItems::BRICK(), VanillaItems::ARCHER_POTTERY_SHERD(), VanillaItems::ANGLER_POTTERY_SHERD()] as $i => $face){
			self::assertTrue($face->equalsExact($drops[$i]));
		}
		self::assertEquals($data, $pot->getSilkTouchDrops($tool)[0]->getCustomBlockData());
		self::assertEquals($data, $pot->getDrops(VanillaItems::AIR())[0]->getCustomBlockData());

		foreach(["minecraft:future_pottery_sherd", "minecraft:diamond"] as $unknown){
			$faces->set(0, new StringTag($unknown));
			$tile->readSaveData($data);
			$drops = $pot->getDrops($tool);
			self::assertCount(1, $drops);
			self::assertEquals($data, $drops[0]->getCustomBlockData());
		}
		$tile->close();
	}

	public function testEmptyItemTagDoesNotBlockThePot() : void{
		Timings::init();
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["removeTile", "getDisplayName"])->getMock();
		foreach([
			CompoundTag::create(),
			CompoundTag::create()->setString("Name", ""),
			CompoundTag::create()->setString("Name", "minecraft:air")->setByte("Count", 1),
			CompoundTag::create()->setString("Name", "minecraft:apple")->setByte("Count", 0)
		] as $itemTag){
			$tile = new DecoratedPot($world, new Vector3(0, 0, 0));
			$tile->readSaveData(CompoundTag::create()->setTag("item", $itemTag));
			$apple = VanillaItems::APPLE();
			self::assertTrue($tile->insertOne($apple), $itemTag->toString());
			$tile->close();
		}
	}
}
