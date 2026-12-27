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
use pocketmine\block\tile\BrushableBlock as TileBrushableBlock;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class BrushableBlockTest extends TestCase{

	public function testBrushingDecayAndSingleDrop() : void{
		Timings::init();
		$tick = 100;
		$drops = [];
		$block = VanillaBlocks::SUSPICIOUS_SAND();

		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(function() use (&$tick) : int{ return $tick; });
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);

		$tile = new TileBrushableBlock($world, new Vector3(0, 0, 0));
		$tile->readSaveData(CompoundTag::create()
			->setString("LootTable", "test")
			->setTag(TileBrushableBlock::TAG_ITEM, VanillaItems::APPLE()->nbtSerialize()));

		$world->method("getTile")->willReturn($tile);
		$world->method("getBlock")->willReturnCallback(function() use (&$block) : Block{ return $block; });
		$world->method("setBlock")->willReturnCallback(function(Vector3 $pos, Block $new) use (&$block, $world) : void{
			$block = clone $new;
			$block->position($world, 0, 0, 0);
		});
		$world->method("dropItem")->willReturnCallback(function(Vector3 $pos, Item $item) use (&$drops) : ?\pocketmine\entity\object\ItemEntity{
			$drops[] = $item;
			return null;
		});
		$block->position($world, 0, 0, 0);

		$brush = function() use (&$block, &$tick) : bool{
			self::assertInstanceOf(SuspiciousSand::class, $block);
			$completed = $block->brush(Facing::UP);
			$tick += 10;
			return $completed;
		};

		$brush();
		$tick -= 10;
		$brush(); //too soon, ignored
		self::assertSame(1, $tile->getBrushCount());
		$brush();
		$brush();
		self::assertInstanceOf(SuspiciousSand::class, $block);
		self::assertSame(2, $block->getBrushedProgress());

		$tick += 40;
		$block->onScheduledUpdate();
		self::assertSame(1, $tile->getBrushCount());
		self::assertSame(1, $block->getBrushedProgress());

		$saved = $tile->saveNBT();
		self::assertSame("test", $saved->getString("LootTable"));
		self::assertNull($tile->getCleanedNBT());

		for($i = 0; $i < 8; $i++){
			self::assertFalse($brush());
		}
		self::assertSame([], $drops);
		self::assertTrue($brush());
		self::assertTrue($block->hasSameTypeId(VanillaBlocks::SAND()));
		self::assertCount(1, $drops);
		self::assertTrue($drops[0]->equalsExact(VanillaItems::APPLE()));

		$tile->close();
	}
}
