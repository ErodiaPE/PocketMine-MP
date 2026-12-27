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

namespace pocketmine\world;

use PHPUnit\Framework\TestCase;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\tile\Chest;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Sign;
use pocketmine\block\tile\Tile;
use pocketmine\block\utils\SignText;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\projectile\Arrow;
use pocketmine\inventory\SimpleInventory;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\timings\Timings;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\WritableWorldProvider;
use function count;

final class UnchangedTileSaveTest extends TestCase{
	private World $world;
	private Chunk $chunk;
	/** @var ChunkData[] */
	private array $written = [];
	private bool $failAfterWrite = false;

	public function setUp() : void{
		Timings::init();
		$this->world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["removeTile", "getDisplayName", "isSpawnChunk"])->getMock();
		$provider = $this->createMock(WritableWorldProvider::class);
		$provider->method("saveChunk")->willReturnCallback(function(int $x, int $z, ChunkData $data) : void{
			$this->written[] = $data;
			if($this->failAfterWrite){
				throw new \RuntimeException("Test");
			}
		});
		(new \ReflectionProperty(World::class, "folderName"))->setValue($this->world, "test");
		(new \ReflectionProperty(World::class, "provider"))->setValue($this->world, $provider);
		(new \ReflectionProperty(World::class, "timings"))->setValue($this->world, new WorldTimings($this->world));
		$this->chunk = new Chunk([], true);
		(new \ReflectionProperty(World::class, "chunks"))->setValue($this->world, [World::chunkHash(0, 0) => $this->chunk]);
	}

	/** Returns whether the chunk was written */
	private function save() : bool{
		$before = count($this->written);
		$this->world->saveChunks();
		return count($this->written) > $before;
	}

	private function addTile(Tile $tile) : void{
		$this->chunk->addTile($tile);
	}

	public function testNarrowerDimensionPreservesHiddenBlocksAndTilesOnSave() : void{
		(new \ReflectionProperty(World::class, "logger"))->setValue($this->world, new \PrefixedLogger(new \SimpleLogger(), "test"));
		(new \ReflectionProperty(World::class, "minY"))->setValue($this->world, Dimension::NETHER->getMinY());
		(new \ReflectionProperty(World::class, "maxY"))->setValue($this->world, Dimension::NETHER->getMaxY());
		$chest = VanillaBlocks::CHEST()->getStateId();
		$this->chunk->setBlockStateId(1, 150, 1, $chest);
		$this->chunk->setBlockStateId(1, 80, 1, VanillaBlocks::STONE()->getStateId());
		$tile = new Chest($this->world, new Vector3(1, 150, 1));
		$tile->getInventory()->setItem(0, VanillaItems::DIAMOND());
		$nbt = $tile->saveNBT();
		$data = new ChunkData($this->chunk->getSubChunks(), true, [], [$nbt]);
		(new \ReflectionMethod(World::class, "initChunk"))->invoke($this->world, 0, 0, $data, $this->chunk);
		self::assertSame([], $this->chunk->getTiles());
		self::assertSame(80, $this->world->getHighestBlockAt(1, 1));
		self::assertTrue($this->save());
		self::assertSame([$nbt], $this->written[0]->getTileNBT());
		self::assertSame($chest, $this->chunk->getBlockStateId(1, 150, 1));

		(new \ReflectionProperty(World::class, "blockStateRegistry"))->setValue($this->world, RuntimeBlockStateRegistry::getInstance());
		$replacement = new Chunk([], true);
		$replacement->setBlockStateId(1, 150, 1, $chest);
		$this->world->setChunk(0, 0, $replacement);
		self::assertTrue($this->save());
		self::assertSame([$nbt], $this->written[1]->getTileNBT());

		$this->world->setChunk(0, 0, new Chunk([], true));
		self::assertTrue($this->save());
		self::assertSame([], $this->written[2]->getTileNBT());
	}

	public function testPendingDespawnIsNotSavedWithChunk() : void{
		$builder = $this->getMockBuilder(Arrow::class)->disableOriginalConstructor()->onlyMethods(["onDispose", "saveNBT", "isFlaggedForDespawn"]);
		$active = $builder->getMock();
		$active->expects(self::once())->method("saveNBT")->willReturn($tag = new CompoundTag());
		$cancelled = $builder->getMock();
		$cancelled->method("isFlaggedForDespawn")->willReturn(true);
		$cancelled->expects(self::never())->method("saveNBT");
		(new \ReflectionProperty(World::class, "entitiesByChunk"))->setValue($this->world, [World::chunkHash(0, 0) => [$active, $cancelled]]);

		self::assertTrue($this->save());
		self::assertSame([$tag], $this->written[0]->getEntityNBT());
	}

	public function testOnlyChangedTilesAreWritten() : void{
		$this->addTile($chest = new Chest($this->world, new Vector3(1, 1, 1)));
		$this->addTile($sign = new Sign($this->world, new Vector3(2, 1, 1)));
		$chest->getInventory()->setItem(0, VanillaItems::APPLE());
		self::assertTrue($this->save());
		self::assertCount(1, $this->written[0]->getTileNBT()[0]->getListTag(Container::TAG_ITEMS)?->getValue() ?? []);
		self::assertFalse($this->save());

		$chest->getInventory()->setItem(1, VanillaItems::DIAMOND());
		self::assertTrue($this->save());
		self::assertCount(2, $this->written[1]->getTileNBT()[0]->getListTag(Container::TAG_ITEMS)?->getValue() ?? []);
		self::assertFalse($this->save());

		$chest->getInventory()->getListeners()->clear();
		$chest->getInventory()->clearAll();
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		$chest->setName("test");
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		$sign->setText(new SignText(["hello"]));
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		$this->chunk->setTerrainDirty();
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		$this->chunk->removeTile($sign);
		self::assertTrue($this->save());
		self::assertFalse($this->save());
	}

	public function testPluginTilesAreCompared() : void{
		$chest = new class($this->world, new Vector3(1, 1, 1)) extends Chest{
			public ?CompoundTag $custom = null;

			public function saveNBT() : CompoundTag{
				return CompoundTag::create()->setTag("custom", $this->custom ??= new CompoundTag());
			}
		};
		$this->addTile($chest);
		self::assertNull($chest->getSaveState()[1]);
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		//same tag object as in the last save
		$chest->custom?->setInt("value", 1);
		self::assertTrue($this->save());
		self::assertFalse($this->save());
	}

	public function testWrittenAgainAfterFailedSave() : void{
		$this->addTile($chest = new Chest($this->world, new Vector3(1, 1, 1)));
		self::assertTrue($this->save());
		self::assertFalse($this->save());

		$chest->getInventory()->setItem(0, VanillaItems::APPLE());
		$this->failAfterWrite = true;
		try{
			$this->save();
			self::fail("Expected the save to fail");
		}catch(\RuntimeException){}
		$this->failAfterWrite = false;

		//same as in the last successful save, but not the same as in the last write
		$chest->getInventory()->clear(0);
		(new \ReflectionProperty(SimpleInventory::class, "contentsRevision"))->setValue($chest->getInventory(), 0);
		self::assertTrue($this->save());
	}
}
