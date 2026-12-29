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

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\tile\DriedGhast as TileDriedGhast;
use pocketmine\entity\Entity;
use pocketmine\entity\HappyGhast;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\PlaySoundPacket;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\utils\Filesystem;
use pocketmine\utils\ReversePriorityQueue;
use pocketmine\world\Dimension;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\leveldb\LevelDB;
use pocketmine\world\sound\DriedGhastSound;
use pocketmine\world\World;
use pocketmine\world\WorldCreationOptions;
use pocketmine\world\WorldTimings;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function random_bytes;
use function reset;
use function sys_get_temp_dir;

final class DriedGhastTest extends TestCase{
	private World&Stub $world;
	private Block $block;
	private ?TileDriedGhast $tile = null;
	private ?Water $water = null;
	private int $tick = 100;
	private int $nextUpdate = 0;
	private Vector3 $position;
	/** @var list<Entity> */
	private array $entities = [];

	protected function setUp() : void{
		Timings::init();
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(fn() : int => $this->tick);
		$this->world = self::createStub(World::class);
		$this->world->method("isLoaded")->willReturn(true);
		$this->world->method("getServer")->willReturn($server);
		$this->world->method("getWaterloggingAt")->willReturnCallback(fn() : ?Water => $this->water);
		$this->world->method("getBlock")->willReturnCallback(fn() : Block => $this->block);
		$this->world->method("getTile")->willReturnCallback(fn() : ?TileDriedGhast => $this->tile);
		$this->world->method("addTile")->willReturnCallback(function(TileDriedGhast $tile) : void{
			$this->tile = $tile;
		});
		$this->world->method("scheduleDelayedBlockUpdate")->willReturnCallback(function(Vector3 $position, int $delay) : void{
			$this->nextUpdate = $this->tick + $delay;
		});
		$this->world->method("setBlock")->willReturnCallback(function(Vector3 $position, Block $block) : void{
			$this->block = clone $block;
			$this->block->position($this->world, 0, 64, 0);
			if(!$block instanceof DriedGhast){
				$this->tile?->close();
				$this->tile = null;
				$this->water = null;
			}
		});
		$this->world->method("addEntity")->willReturnCallback(function(Entity $entity) : void{
			$this->entities[] = $entity;
		});
		$this->position = new Vector3(0, 64, 0);
		$this->block = VanillaBlocks::DRIED_GHAST();
		$this->block->position($this->world, 0, 64, 0);
	}

	protected function tearDown() : void{
		$this->tile?->close();
		foreach($this->entities as $entity){
			$entity->close();
		}
	}

	public function testThreeStagesThenOneGhastlingWithWaterPreserved() : void{
		$water = VanillaBlocks::WATER()->setStill();
		$this->water = $water;
		$this->getGhastBlock()->resumeHydration(true);
		for($level = 1; $level <= 4; ++$level){
			$this->tick += DriedGhast::REHYDRATION_STAGE_TICKS - 1;
			$this->getGhastBlock()->onScheduledUpdate();
			self::assertSame($this->tick + 1, $this->nextUpdate);
			self::assertSame($level - 1, $this->getGhastBlock()->getRehydrationLevel());
			self::assertCount(0, $this->entities);
			++$this->tick;
			$this->getGhastBlock()->onScheduledUpdate();
		}
		self::assertSame($water->getStateId(), $this->block->getStateId());
		self::assertCount(1, $this->entities);
		self::assertInstanceOf(HappyGhast::class, $this->entities[0]);
		self::assertTrue($this->entities[0]->isBaby());
		self::assertEqualsWithDelta(0.95, $this->entities[0]->getSize()->getWidth(), 0.00001);
		self::assertNull($this->tile);
	}

	public function testDrainReversesStagesAndDropsAreDry() : void{
		$this->getGhastBlock()->setRehydrationLevel(2);
		$this->water = VanillaBlocks::WATER();
		$this->getGhastBlock()->resumeHydration();
		$this->tick += DriedGhast::REHYDRATION_STAGE_TICKS - 1;
		$this->water = null;
		$this->getGhastBlock()->resumeHydration();
		++$this->tick;
		$this->getGhastBlock()->onScheduledUpdate();
		self::assertSame(2, $this->getGhastBlock()->getRehydrationLevel());
		$this->tick = $this->nextUpdate;
		$this->getGhastBlock()->onScheduledUpdate();
		self::assertSame(1, $this->getGhastBlock()->getRehydrationLevel());
		self::assertTrue($this->getGhastBlock()->asItem()->equalsExact(VanillaBlocks::DRIED_GHAST()->asItem()));
		$this->tick = $this->nextUpdate;
		$this->getGhastBlock()->onScheduledUpdate();
		self::assertSame(0, $this->getGhastBlock()->getRehydrationLevel());
		self::assertSame([], $this->entities);
	}

	public function testWaterAndTimerSurviveChunkReloadFromLevelDb() : void{
		$path = Path::join(sys_get_temp_dir(), "pmmp-dried-ghast-" . bin2hex(random_bytes(8)));
		LevelDB::generate($path, "test", WorldCreationOptions::create());
		$logger = new \SimpleLogger();
		$provider = new LevelDB($path, $logger);
		try{
			$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
			$updates = new ReversePriorityQueue();
			$updates->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
			foreach([
				"folderName" => "dried-ghast-test",
				"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
				"chunks" => [World::chunkHash(0, 0) => new Chunk([], true)],
				"dimension" => Dimension::OVERWORLD,
				"minY" => Dimension::OVERWORLD->getMinY(),
				"maxY" => Dimension::OVERWORLD->getMaxY(),
				"server" => $this->world->getServer(),
				"scheduledBlockUpdateQueue" => $updates,
				"neighbourBlockUpdateQueue" => new \SplQueue(),
				"provider" => $provider,
				"logger" => new \PrefixedLogger($logger, "test"),
			] as $property => $value){
				(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
			}
			$world->timings = new WorldTimings($world);
			$position = new Vector3(2, 64, 3);
			$water = VanillaBlocks::WATER()->setStill();
			$world->setBlock($position, $water, false);
			$world->setBlock($position, VanillaBlocks::DRIED_GHAST()->setRehydrationLevel(1), false);
			$this->tick += 300;
			$world->saveChunks();
			self::assertTrue($provider->flushAsyncWrites());
			self::assertTrue($world->unloadChunk(0, 0, safe: false, trySave: false));

			$this->tick = 18000;
			self::assertNotNull($world->loadChunk(0, 0));
			$tile = $world->getTile($position);
			self::assertInstanceOf(TileDriedGhast::class, $tile);
			self::assertTrue($tile->isHydrating());
			self::assertSame(DriedGhast::REHYDRATION_STAGE_TICKS - 300, $tile->getRemainingTicks());
			$block = $world->getBlock($position);
			self::assertInstanceOf(DriedGhast::class, $block);
			self::assertSame(1, $block->getRehydrationLevel());
			self::assertSame($water->getStateId(), $block->getWater()?->getStateId());

			$this->tick += $tile->getRemainingTicks();
			$block->onScheduledUpdate();
			$block = $world->getBlock($position);
			self::assertInstanceOf(DriedGhast::class, $block);
			self::assertSame(2, $block->getRehydrationLevel());
			self::assertSame($water->getStateId(), $block->getWater()?->getStateId());

			$this->tick += DriedGhast::REHYDRATION_STAGE_TICKS;
			$block->onScheduledUpdate();
			$block = $world->getBlock($position);
			self::assertInstanceOf(DriedGhast::class, $block);
			self::assertSame(3, $block->getRehydrationLevel());

			$this->tick += DriedGhast::REHYDRATION_STAGE_TICKS;
			$block->onScheduledUpdate();
			self::assertSame($water->getStateId(), $world->getBlock($position)->getStateId());
			self::assertNull($world->getWaterloggingAt(2, 64, 3));
			self::assertNull($world->getTile($position));
			self::assertCount(1, $world->getChunkEntities(0, 0));
			$world->saveChunks();
			self::assertTrue($provider->flushAsyncWrites());
			self::assertTrue($world->unloadChunk(0, 0, safe: false, trySave: false));
			self::assertNotNull($world->loadChunk(0, 0));
			self::assertSame($water->getStateId(), $world->getBlock($position)->getStateId());
			$entities = $world->getChunkEntities(0, 0);
			self::assertCount(1, $entities);
			$ghastling = reset($entities);
			self::assertInstanceOf(HappyGhast::class, $ghastling);
			self::assertTrue($ghastling->isBaby());
			self::assertTrue($world->unloadChunk(0, 0, safe: false, trySave: false));
		}finally{
			$provider->close();
			Filesystem::recursiveUnlink($path);
		}
	}

	public function testHydrationSoundsUseBedrockNames() : void{
		foreach(DriedGhastSound::cases() as $sound){
			[$packet] = $sound->encode($this->position);
			self::assertInstanceOf(PlaySoundPacket::class, $packet);
			self::assertSame($sound->value, $packet->soundName);
		}
	}

	private function getGhastBlock() : DriedGhast{
		self::assertInstanceOf(DriedGhast::class, $this->block);
		return $this->block;
	}
}
