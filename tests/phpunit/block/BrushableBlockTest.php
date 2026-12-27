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
use pocketmine\block\utils\ArchaeologyLoot;
use pocketmine\event\block\BlockFormEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\World;
use const PHP_INT_MAX;

final class BrushableBlockTest extends TestCase{
	public function testVanillaTablesProduceReadableItems() : void{
		foreach([
			"cold_ocean_ruins_brushable_block" => 10,
			"desert_pyramid_brushable_block" => 8,
			"desert_well_brushable_block" => 12,
			"trail_ruins_brushable_block_common" => 31,
			"trail_ruins_brushable_block_rare" => 12,
			"warm_ocean_ruins_brushable_block" => 10,
		] as $name => $expectedTypes){
			$types = [];
			for($seed = 1; $seed <= 512; ++$seed){
				$item = ArchaeologyLoot::resolve("loot_tables/entities/$name.json", $seed);
				self::assertNotNull($item, "$name seed $seed");
				self::assertSame(1, $item->getCount());
				self::assertTrue(Item::nbtDeserialize($item->nbtSerialize())->equalsExact($item));
				$types[$item->getStateId()] = true;
			}
			self::assertCount($expectedTypes, $types, $name);
		}
		self::assertTrue(ArchaeologyLoot::resolve("loot_tables/entities/empty_brushable_block.json", null)?->isNull());
		self::assertNull(ArchaeologyLoot::resolve("custom/desert_well_brushable_block.json", null));
	}

	public function testUnknownTableAndSeedSurviveResolutionAttempt() : void{
		$world = self::createStub(World::class);
		$world->method("isLoaded")->willReturn(true);
		$tile = new TileBrushableBlock($world, new Vector3(0, 0, 0));
		$tile->readSaveData(CompoundTag::create()
			->setString("LootTable", "loot_tables/entities/custom_brushable_block.json")
			->setLong("LootTableSeed", PHP_INT_MAX)
			->setTag(TileBrushableBlock::TAG_ITEM, CompoundTag::create()));
		$before = $tile->saveNBT();
		self::assertNull($tile->resolveHiddenItem());
		self::assertTrue($before->equals($tile->saveNBT()));
		$tile->close();
	}

	public function testCancelledCompletionCanBeRetriedAfterReloadWithoutDuplicatingLoot() : void{
		Timings::init();
		$tick = 100;
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{ return $tick; });
		$world = self::createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->method("getServer")->willReturn($server);
		$block = VanillaBlocks::SUSPICIOUS_GRAVEL()->setBrushedProgress(3);
		$block->position($world, 0, 0, 0);
		$current = $block;
		$world->method("getBlock")->willReturnCallback(static function() use (&$current) : Block{ return $current; });

		$lootTable = "loot_tables/entities/trail_ruins_brushable_block_rare.json";
		$tile = new TileBrushableBlock($world, new Vector3(0, 0, 0));
		$tile->readSaveData(CompoundTag::create()->setString("LootTable", $lootTable)->setLong("LootTableSeed", -4294967297));
		$tile->setBrushCount(9);
		$world->method("getTile")->willReturnCallback(static function() use (&$tile) : TileBrushableBlock{ return $tile; });
		$world->expects(self::once())->method("setBlock")->willReturnCallback(static function(Vector3 $position, Block $result) use (&$current) : void{
			$current = $result;
		});
		$expected = ArchaeologyLoot::resolve($lootTable, -4294967297);
		self::assertNotNull($expected);
		$world->expects(self::once())->method("dropItem")->willReturnCallback(static function(Vector3 $position, Item $item) use ($expected) : null{
			self::assertTrue($item->equalsExact($expected));
			return null;
		});

		$list = HandlerListManager::global()->getListFor(BlockFormEvent::class);
		$listener = new RegisteredListener(static function(BlockFormEvent $event) use (&$tick, $block) : void{
			$tick += 10;
			self::assertFalse($block->brush());
			$event->cancel();
		}, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("brushable test"));
		$list->register($listener);
		try{
			self::assertFalse($block->brush());
		}finally{
			$list->unregister($listener);
		}

		$saved = $tile->saveNBT();
		self::assertSame($lootTable, $saved->getString("LootTable"));
		self::assertSame(-4294967297, $saved->getLong("LootTableSeed"));
		$tile->close();
		$tile = new TileBrushableBlock($world, new Vector3(0, 0, 0));
		$tile->readSaveData($saved);
		self::assertTrue($tile->getHiddenItem()?->equalsExact($expected));
		for($i = 0; $i < 3; ++$i){
			self::assertFalse($block->brush());
			$tick += 10;
		}
		self::assertTrue($block->brush());
		self::assertTrue($current->hasSameTypeId(VanillaBlocks::GRAVEL()));
		$tick += 10;
		self::assertFalse($block->brush());
		$tile->close();
	}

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
