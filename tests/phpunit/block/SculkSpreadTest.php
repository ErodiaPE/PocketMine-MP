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
use pocketmine\block\tile\SculkCatalyst as TileSculkCatalyst;
use pocketmine\event\block\BlockSpreadEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\plugin\Plugin;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

final class SculkSpreadTest extends TestCase{
	private World $world;
	/** @var array<int, Block> */
	private array $blocks = [];
	/** @var list<TileSculkCatalyst> */
	private array $catalysts = [];
	private int $spreadWrites = 0;
	private int $unloadedFromX = 16;

	protected function setUp() : void{
		Timings::init();
		$world = self::createStub(World::class);
		$this->world = $world;
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturnCallback(static fn(int $x, int $y, int $z) : bool => $y >= World::Y_MIN && $y < World::Y_MAX);
		$world->method("isInLoadedTerrain")->willReturnCallback(fn(Vector3 $position) : bool => $position->getFloorX() < $this->unloadedFromX);
		$world->method("getBlock")->willReturnCallback(function(Vector3 $position) : Block{
			self::assertTrue($this->world->isInLoadedTerrain($position));
			$x = $position->getFloorX();
			$y = $position->getFloorY();
			$z = $position->getFloorZ();
			$block = clone ($this->blocks[World::blockHash($x, $y, $z)] ?? VanillaBlocks::AIR());
			$block->position($this->world, $x, $y, $z);
			return $block;
		});
		$world->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			self::assertTrue($this->world->isInLoadedTerrain($position));
			if(!$block instanceof SculkCatalyst){
				++$this->spreadWrites;
			}
			$this->put($position->getFloorX(), $position->getFloorY(), $position->getFloorZ(), $block);
		});
		$chunk = new Chunk([], true);
		$world->method("getChunk")->willReturnCallback(static fn(int $x, int $z) : ?Chunk => $x === 0 && $z === 0 ? $chunk : null);
		foreach([5, 9] as $y){
			$this->put(7, $y, 7, VanillaBlocks::SCULK_CATALYST());
			$tile = new TileSculkCatalyst($world, new Vector3(7, $y, 7));
			$chunk->addTile($tile);
			$this->catalysts[] = $tile;
		}
	}

	protected function tearDown() : void{
		foreach($this->catalysts as $tile){
			$tile->close();
		}
	}

	private function put(int $x, int $y, int $z, Block $block) : void{
		$this->blocks[World::blockHash($x, $y, $z)] = clone $block;
	}

	private function at(int $x, int $y, int $z) : Block{
		return $this->world->getBlock(new Vector3($x, $y, $z));
	}

	public function testNearestCatalystSeedsSculkAndGrowsSupportedVeinsWithRemainingXp() : void{
		$this->put(7, 7, 7, VanillaBlocks::STONE());
		$this->put(8, 7, 7, VanillaBlocks::DIRT());
		$death = new Vector3(7.5, 8, 7.5);
		self::assertSame(0, SculkCatalyst::consumeExperience($death, $this->world, 0));
		$catalyst = $this->at(7, 9, 7);
		self::assertInstanceOf(SculkCatalyst::class, $catalyst);
		self::assertFalse($catalyst->isBloom());
		self::assertSame(0, SculkCatalyst::consumeExperience($death, $this->world, 2));
		$catalyst = $this->at(7, 9, 7);
		self::assertInstanceOf(SculkCatalyst::class, $catalyst);
		self::assertTrue($catalyst->isBloom());
		$catalyst = $this->at(7, 5, 7);
		self::assertInstanceOf(SculkCatalyst::class, $catalyst);
		self::assertFalse($catalyst->isBloom());
		self::assertInstanceOf(Sculk::class, $this->at(7, 7, 7));
		$vein = $this->at(8, 8, 7);
		self::assertInstanceOf(SculkVein::class, $vein);
		self::assertSame([Facing::DOWN => Facing::DOWN], $vein->getFaces());
		self::assertSame(0, SculkCatalyst::consumeExperience(new Vector3(8.5, 8, 7.5), $this->world, 1));
		self::assertInstanceOf(Sculk::class, $this->at(8, 7, 7));
		self::assertSame(3, $this->spreadWrites);
	}

	public function testSpreadRespectsTheChargeCapAndUnloadedChunks() : void{
		for($x = 10; $x <= 16; ++$x){
			for($z = 3; $z <= 11; ++$z){
				$this->put($x, 7, $z, VanillaBlocks::STONE());
			}
		}
		self::assertSame(76, SculkCatalyst::consumeExperience(new Vector3(15.5, 8, 7.5), $this->world, 100));
		self::assertSame(24, $this->spreadWrites);
		$this->unloadedFromX = 17;
		self::assertSame(BlockTypeIds::STONE, $this->at(16, 7, 7)->getTypeId());
		self::assertSame(BlockTypeIds::AIR, $this->at(16, 8, 7)->getTypeId());
	}

	public function testVeinOnlyConvertsTerrainOnItsOwnFaces() : void{
		$this->put(7, 7, 7, VanillaBlocks::IRON());
		$this->put(8, 8, 7, VanillaBlocks::DIRT());
		$this->put(7, 8, 7, VanillaBlocks::SCULK_VEIN()->setFace(Facing::DOWN, true));

		self::assertSame(3, SculkCatalyst::consumeExperience(new Vector3(7.5, 8, 7.5), $this->world, 3));
		self::assertSame(BlockTypeIds::DIRT, $this->at(8, 8, 7)->getTypeId());
		self::assertSame(0, $this->spreadWrites);
	}

	public function testCancelledSpreadLeavesTheBlockAndXpAvailable() : void{
		$this->put(7, 7, 7, VanillaBlocks::STONE());
		$handler = static function(BlockSpreadEvent $event) : void{
			self::assertInstanceOf(SculkCatalyst::class, $event->getSource());
			self::assertInstanceOf(Sculk::class, $event->getNewState());
			$event->cancel();
		};
		$list = HandlerListManager::global()->getListFor(BlockSpreadEvent::class);
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("sculk spread test"));
		$list->register($listener);
		try{
			self::assertSame(4, SculkCatalyst::consumeExperience(new Vector3(7.5, 8, 7.5), $this->world, 4));
			self::assertSame(0, $this->spreadWrites);
			self::assertSame(BlockTypeIds::STONE, $this->at(7, 7, 7)->getTypeId());
		}finally{
			$list->unregister($listener);
		}
	}
}
