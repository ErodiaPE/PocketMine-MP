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

namespace pocketmine\world\light;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\generator\normal\Normal;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\utils\SubChunkExplorer;
use pocketmine\world\World;
use function array_map;
use function chunklight_calculate;
use function chunklight_propagate;
use function count;
use function range;
use function substr;

/**
 * Compares the chunklight extension with the PHP implementation, which subclasses of the light updates always use.
 */
#[RequiresPhpExtension('chunklight')]
class NativeLightTest extends TestCase{

	private static function randomWorld(int $seed, int $radius) : SimpleChunkManager{
		$random = new Random($seed);
		$world = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$generator = new Normal($seed, "");
		$blocks = self::blocks();
		for($x = -$radius; $x <= $radius; ++$x){
			for($z = -$radius; $z <= $radius; ++$z){
				$world->setChunk($x, $z, $chunk = new Chunk([], false));
				if($seed % 3 !== 0){ //also test empty worlds with only the blocks added below
					$generator->generateChunk($world, $x, $z);
				}
				for($i = 0; $i < 400; ++$i){
					//clusters create caves, roofs and light sources close to each other
					$y = $random->nextBoundedInt(5) === 0 ? $random->nextRange(World::Y_MIN, World::Y_MAX - 1) : $random->nextRange(50, 90);
					$chunk->setBlockStateId($random->nextBoundedInt(16), $y, $random->nextBoundedInt(16), $blocks[$random->nextBoundedInt(count($blocks))]->getStateId());
				}
				$chunk->setBlockStateId($random->nextBoundedInt(16), World::Y_MAX - 1, 3, VanillaBlocks::STONE()->getStateId());
				$chunk->setBlockStateId($random->nextBoundedInt(16), World::Y_MAX - 1, 4, VanillaBlocks::OAK_LEAVES()->getStateId());
			}
		}
		return $world;
	}

	/** @return Block[] */
	private static function blocks() : array{
		return [
			VanillaBlocks::AIR(), VanillaBlocks::STONE(), VanillaBlocks::GLASS(), VanillaBlocks::OAK_LEAVES(), VanillaBlocks::WATER(),
			VanillaBlocks::GLOWSTONE(), VanillaBlocks::TORCH(), VanillaBlocks::LAVA(), VanillaBlocks::REDSTONE_TORCH(), VanillaBlocks::ICE()
		];
	}

	private static function phpUpdate(SimpleChunkManager $world, bool $sky) : LightUpdate{
		$registry = RuntimeBlockStateRegistry::getInstance();
		return $sky ?
			new class(new SubChunkExplorer($world), $registry->lightFilter, $registry->blocksDirectSkyLight) extends SkyLightUpdate{} :
			new class(new SubChunkExplorer($world), $registry->lightFilter, $registry->light) extends BlockLightUpdate{};
	}

	private static function nativeUpdate(SimpleChunkManager $world, bool $sky) : LightUpdate{
		$registry = RuntimeBlockStateRegistry::getInstance();
		return $sky ?
			new SkyLightUpdate(new SubChunkExplorer($world), $registry->lightFilter, $registry->blocksDirectSkyLight) :
			new BlockLightUpdate(new SubChunkExplorer($world), $registry->lightFilter, $registry->light);
	}

	private static function assertSameLight(Chunk $expected, Chunk $actual, string $message) : void{
		self::assertSame($expected->getHeightMapArray(), $actual->getHeightMapArray(), "$message: height map");
		foreach($expected->getSubChunks() as $y => $subChunk){
			self::assertTrue($subChunk->getBlockSkyLightArray()->getData() === $actual->getSubChunk($y)->getBlockSkyLightArray()->getData(), "$message: sky light in subchunk $y");
			self::assertTrue($subChunk->getBlockLightArray()->getData() === $actual->getSubChunk($y)->getBlockLightArray()->getData(), "$message: block light in subchunk $y");
		}
	}

	/**
	 * @phpstan-return list<array{int}>
	 */
	public static function seeds() : array{
		return array_map(fn(int $seed) => [$seed], range(1, 3));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('seeds')]
	public function testWorldUpdates(int $seed) : void{
		$phpWorld = self::randomWorld($seed, 1);
		$nativeWorld = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		for($x = -1; $x <= 1; ++$x){
			for($z = -1; $z <= 1; ++$z){
				$chunk = $phpWorld->getChunk($x, $z);
				self::assertNotNull($chunk);
				$nativeWorld->setChunk($x, $z, clone $chunk);
			}
		}

		$check = function(string $message) use ($phpWorld, $nativeWorld) : void{
			for($x = -1; $x <= 1; ++$x){
				for($z = -1; $z <= 1; ++$z){
					$expected = $phpWorld->getChunk($x, $z);
					$actual = $nativeWorld->getChunk($x, $z);
					self::assertNotNull($expected);
					self::assertNotNull($actual);
					self::assertSameLight($expected, $actual, "$message, chunk $x $z");
				}
			}
		};

		//light crosses chunk borders here, and stops at the missing chunks around
		for($x = -1; $x <= 1; ++$x){
			for($z = -1; $z <= 1; ++$z){
				foreach([true, false] as $sky){
					$php = self::phpUpdate($phpWorld, $sky);
					$native = self::nativeUpdate($nativeWorld, $sky);
					self::assertSame($php->recalculateChunk($x, $z), $native->recalculateChunk($x, $z));
					self::assertSame($php->execute(), $native->execute(), "Number of visited blocks");
				}
			}
		}
		$check("Seed $seed, whole chunks");

		$random = new Random($seed);
		$blocks = self::blocks();
		for($round = 0; $round < 25; ++$round){
			$updates = [];
			for($i = 0, $count = $random->nextRange(1, 6); $i < $count; ++$i){
				$x = $random->nextRange(-16, 31);
				$z = $random->nextRange(-16, 31);
				$chunk = $phpWorld->getChunk($x >> 4, $z >> 4);
				self::assertNotNull($chunk);
				$surface = ($chunk->getHighestBlockAt($x & 15, $z & 15) ?? 0) + 1;
				$y = $round % 5 === 0 ? $random->nextRange(World::Y_MIN, World::Y_MAX - 1) : $surface - $random->nextBoundedInt(4);
				if($y < World::Y_MIN || $y >= World::Y_MAX){
					continue;
				}
				$state = $blocks[$random->nextBoundedInt(count($blocks))]->getStateId();
				$chunk->setBlockStateId($x & 15, $y, $z & 15, $state);
				$nativeWorld->getChunk($x >> 4, $z >> 4)?->setBlockStateId($x & 15, $y, $z & 15, $state);
				$updates[] = [$x, $y, $z];
			}
			foreach([true, false] as $sky){
				$php = self::phpUpdate($phpWorld, $sky);
				$native = self::nativeUpdate($nativeWorld, $sky);
				foreach($updates as [$x, $y, $z]){
					$php->recalculateNode($x, $y, $z);
					$native->recalculateNode($x, $y, $z);
				}
				self::assertSame($php->execute(), $native->execute(), "Number of visited blocks");
			}
			$check("Seed $seed, round $round");
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('seeds')]
	public function testChunkPopulation(int $seed) : void{
		$world = self::randomWorld($seed, 0);
		$chunk = $world->getChunk(0, 0);
		self::assertNotNull($chunk);

		$expected = clone $chunk;
		$expectedWorld = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$expectedWorld->setChunk(0, 0, $expected);
		foreach([false, true] as $sky){
			$update = self::phpUpdate($expectedWorld, $sky);
			$update->recalculateChunk(0, 0);
			$update->execute();
		}

		$actual = null;
		$task = new LightPopulationTask($chunk, function(array $blockLight, array $skyLight, array $heightMap) use ($chunk, &$actual) : void{
			$actual = clone $chunk;
			$actual->setHeightMapArray($heightMap);
			foreach($actual->getSubChunks() as $y => $subChunk){
				$subChunk->setBlockLightArray($blockLight[$y]);
				$subChunk->setBlockSkyLightArray($skyLight[$y]);
			}
		});
		$task->onRun();
		$task->onCompletion();
		self::assertInstanceOf(Chunk::class, $actual);
		self::assertSameLight($expected, $actual, "Seed $seed");
	}

	public function testInvalidData() : void{
		$registry = RuntimeBlockStateRegistry::getInstance();
		$terrain = FastChunkSerializer::serializeTerrain(new Chunk([], false));
		$calculate = fn(string $terrain) => chunklight_calculate($terrain, Chunk::MIN_SUBCHUNK_INDEX, Chunk::MAX_SUBCHUNK_INDEX, $registry->lightFilter, $registry->light, $registry->blocksDirectSkyLight);
		self::assertNotNull($calculate($terrain));
		self::assertNull($calculate("\x00\x01" . substr($terrain, 2)), "Incomplete chunks must use the PHP version");
		foreach(["", substr($terrain, 0, -1), substr($terrain, 0, 100)] as $truncated){
			try{
				$calculate($truncated);
				self::fail("Truncated data was accepted");
			}catch(\ValueError){
				//expected
			}
		}
		$this->expectExceptionMessage("from the loader");
		chunklight_propagate([[0, 0, 0, 15]], [], fn() => throw new \RuntimeException("from the loader"));
	}
}
