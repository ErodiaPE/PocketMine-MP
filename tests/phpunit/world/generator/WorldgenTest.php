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

namespace pocketmine\world\generator;

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\world\ChunkLoader;
use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\generator\bridge\ChunkDecoder;
use pocketmine\world\generator\bridge\GenerationException;
use pocketmine\world\generator\bridge\VanillaEnd;
use pocketmine\world\generator\executor\ThreadLocalGeneratorContext;
use pocketmine\world\World;
use pocketmine\world\WorldCreationOptions;
use function array_fill;
use function chr;
use function count;
use function erodia_worldgen_chunk;
use function extension_loaded;
use function in_array;
use function ini_get;
use function intdiv;
use function pack;
use function str_repeat;
use function strlen;
use function substr;
use const PHP_INT_MAX;

class WorldgenTest extends TestCase{

	private const SEED = 236621124415672384;
	private const AIR_HASH = 3690217760;
	private const STONE_HASH = 2150698529;

	public function testNativeStructureToggle() : void{
		if(!extension_loaded("worldgen")){
			self::markTestSkipped("Requires the worldgen extension");
		}

		foreach([
			["nether", 331, 58, 59, VanillaBlocks::NETHER_BRICKS()],
			["end", 1109, 68, 8, VanillaBlocks::END_GATEWAY()],
			["overworld", 287, -19, 131, VanillaBlocks::TRIAL_SPAWNER()]
		] as [$dimension, $x, $y, $z, $block]){
			foreach([true, false] as $enabled){
				$chunk = ChunkDecoder::decode(erodia_worldgen_chunk($dimension, self::SEED, $enabled, $x >> 4, $z >> 4));
				self::assertSame($enabled, $block->getStateId() === $chunk->getBlockStateId($x & 15, $y, $z & 15), $dimension);
			}
		}
	}

	public function testEmbeddedTerraformGenerator() : void{
		$engine = ini_get("worldgen.terraform_dir");
		if(!extension_loaded("worldgen") || $engine === false || $engine === ""){
			self::markTestSkipped("Requires worldgen with the TerraformGenerator engine configured");
		}

		// Re-enable structures to catch settings leaking between worlds sharing the JVM.
		foreach([true, false, true] as $enabled){
			$dungeon = ChunkDecoder::decode(erodia_worldgen_chunk("terraform", self::SEED, $enabled, -92, -39));
			$spawner = VanillaBlocks::MONSTER_SPAWNER()->getStateId();
			$found = false;
			foreach($dungeon->getSubChunks() as $section){
				foreach($section->getBlockLayers() as $layer){
					if(in_array($spawner, $layer->getPalette(), true)){
						$found = true;
					}
				}
			}
			self::assertSame($enabled, $found);
		}
		// Exercises a desert well schematic and the badlands height transform.
		$well = ChunkDecoder::decode(erodia_worldgen_chunk("terraform", self::SEED, true, -9, -93));
		self::assertSame(VanillaBlocks::BEDROCK()->getStateId(), $well->getBlockStateId(8, World::Y_MIN, 8));
	}

	/**
	 * @return string[][]
	 * @phpstan-return array<string, array{string}>
	 */
	public static function generatorNameProvider() : array{
		return [
			"vanilla" => ["vanilla"],
			"vanilla_nether" => ["vanilla_nether"],
			"vanilla_end" => ["vanilla_end"],
			"terraform" => ["terraform"]
		];
	}

	/**
	 * @dataProvider generatorNameProvider
	 */
	public function testRegistration(string $name) : void{
		$manager = GeneratorManager::getInstance();
		$entry = $manager->getGenerator($name);

		self::assertNotNull($entry);
		self::assertFalse($entry->isFast());
		self::assertSame($name, $manager->getGeneratorName($entry->getGeneratorClass()));
	}

	/**
	 * @dataProvider generatorNameProvider
	 */
	public function testValidOptions(string $name) : void{
		$entry = GeneratorManager::getInstance()->getGenerator($name);
		self::assertNotNull($entry);

		foreach(["", "structures=false", "structures=true"] as $options){
			$entry->validateGeneratorOptions($options);
		}
	}

	/**
	 * @return string[][]
	 * @phpstan-return iterable<string, array{string, string}>
	 */
	public static function invalidOptionsProvider() : iterable{
		$invalid = [
			"structures=yes",
			"structures=1",
			"structures=",
			"unknown=true",
			"structures=true;structures=false",
			"port=19145",
			"structures=false;port=19145"
		];
		foreach(self::generatorNameProvider() as [$name]){
			foreach($invalid as $options){
				yield "$name $options" => [$name, $options];
			}
		}
	}

	/**
	 * @dataProvider invalidOptionsProvider
	 */
	public function testInvalidOptions(string $name, string $options) : void{
		$entry = GeneratorManager::getInstance()->getGenerator($name);
		self::assertNotNull($entry);

		$this->expectException(InvalidGeneratorOptionsException::class);
		$entry->validateGeneratorOptions($options);
	}

	public function testLegacyAliases() : void{
		$manager = GeneratorManager::getInstance();
		foreach(["hell" => "nether", "default" => "normal"] as $alias => $name){
			$entry = $manager->getGenerator($name);
			self::assertNotNull($entry);
			self::assertSame($entry, $manager->getGenerator($alias));
		}
	}

	public function testDefaultGeneratorForNewWorlds() : void{
		$manager = GeneratorManager::getInstance();
		$name = extension_loaded("worldgen") ? "overworld" : "normal";
		$entry = $manager->getGenerator($name);
		self::assertNotNull($entry);

		self::assertSame($name, GeneratorManager::getDefaultGeneratorName());
		self::assertSame($entry, $manager->getGeneratorForNewWorld("DEFAULT"));
		self::assertSame($entry->getGeneratorClass(), WorldCreationOptions::create()->getGeneratorClass());

		$vanilla = $manager->getGenerator("vanilla");
		self::assertNotNull($vanilla);
		self::assertSame($vanilla, $manager->getGenerator("overworld"));

		foreach(["normal", "flat"] as $explicit){
			$explicitEntry = $manager->getGenerator($explicit);
			self::assertNotNull($explicitEntry);
			self::assertSame($explicitEntry, $manager->getGeneratorForNewWorld($explicit));
		}

		//existing worlds saved as "default" must keep legacy terrain on load
		self::assertSame($manager->getGenerator("normal"), $manager->getGenerator("default"));
	}

	/**
	 * @param int<0, 16> $bits
	 * @param list<int>  $palette
	 * @param list<int>  $indices 4096 palette indices in XZY order, unused when $bits is 0
	 */
	private static function palette(int $bits, array $palette, array $indices = []) : string{
		$result = chr($bits) . pack("v", count($palette)) . pack("V*", ...$palette);
		if($bits === 0){
			return $result;
		}

		$perWord = intdiv(32, $bits);
		$words = array_fill(0, intdiv(4096 + $perWord - 1, $perWord), 0);
		foreach($indices as $i => $index){
			$words[intdiv($i, $perWord)] |= $index << (($i % $perWord) * $bits);
		}
		return $result . pack("V*", ...$words);
	}

	private static function uniformSection(int $blockHash = self::AIR_HASH, int $biomeId = BiomeIds::OCEAN) : string{
		return chr(1) . self::palette(0, [$blockHash]) . self::palette(0, [$biomeId]);
	}

	private static function payload(string $firstSection) : string{
		return "EWG1" . $firstSection . str_repeat(self::uniformSection(), 23);
	}

	public function testDecode() : void{
		$blocks = [];
		$biomes = [];
		for($i = 0; $i < 4096; ++$i){
			$blocks[] = ($i % 7 === 0) ? 1 : 0;
			$biomes[] = $i % 5;
		}
		$biomeIds = [BiomeIds::OCEAN, BiomeIds::PLAINS, BiomeIds::DESERT, BiomeIds::FOREST, BiomeIds::TAIGA];

		//width 3 leaves padding bits in every word, so straddling indices would be detected
		$mixed = chr(2) .
			self::palette(1, [self::AIR_HASH, self::STONE_HASH], $blocks) .
			self::palette(0, [self::STONE_HASH]) .
			self::palette(3, $biomeIds, $biomes);

		//sections -4 (mixed), -3..-1 (air), 0 (stone), 1..18 (air), 19 (stone)
		$chunk = ChunkDecoder::decode("EWG1" .
			$mixed .
			str_repeat(self::uniformSection(), 3) .
			self::uniformSection(self::STONE_HASH, BiomeIds::PLAINS) .
			str_repeat(self::uniformSection(), 18) .
			self::uniformSection(self::STONE_HASH, BiomeIds::DESERT)
		);

		$air = VanillaBlocks::AIR()->getStateId();
		$stone = VanillaBlocks::STONE()->getStateId();
		$liquidLayers = $chunk->getSubChunk(-4)->getBlockLayers();
		self::assertCount(2, $liquidLayers);

		for($i = 0; $i < 4096; ++$i){
			$x = $i >> 8;
			$z = ($i >> 4) & 0xf;
			$y = $i & 0xf;

			self::assertSame($blocks[$i] === 1 ? $stone : $air, $chunk->getBlockStateId($x, $y - 64, $z));
			self::assertSame($stone, $liquidLayers[1]->get($x, $y, $z));
			self::assertSame($biomeIds[$biomes[$i]], $chunk->getBiomeId($x, $y - 64, $z));
		}

		foreach([
			[-48, $air, BiomeIds::OCEAN],
			[-1, $air, BiomeIds::OCEAN],
			[0, $stone, BiomeIds::PLAINS],
			[15, $stone, BiomeIds::PLAINS],
			[16, $air, BiomeIds::OCEAN],
			[303, $air, BiomeIds::OCEAN],
			[304, $stone, BiomeIds::DESERT],
			[319, $stone, BiomeIds::DESERT]
		] as [$y, $block, $biome]){
			self::assertSame($block, $chunk->getBlockStateId(15, $y, 15), "Block at y=$y");
			self::assertSame($biome, $chunk->getBiomeId(15, $y, 15), "Biome at y=$y");
		}
	}

	/**
	 * @return string[][]
	 * @phpstan-return iterable<string, array{string}>
	 */
	public static function invalidPayloadProvider() : iterable{
		$section = self::uniformSection();
		$valid = self::payload($section);
		$biome = self::palette(0, [BiomeIds::OCEAN]);

		yield "empty" => [""];
		yield "bad header" => ["EWG2" . substr($valid, 4)];
		yield "truncated header" => ["EWG"];
		yield "header only" => ["EWG1"];
		yield "missing section" => [substr($valid, 0, -strlen($section))];
		yield "truncated last byte" => [substr($valid, 0, -1)];
		yield "truncated palette size" => ["EWG1" . chr(1) . chr(0) . chr(1)];
		yield "truncated words" => ["EWG1" . chr(1) . chr(1) . pack("vVV", 2, self::AIR_HASH, self::STONE_HASH) . str_repeat("\x00", 100)];
		yield "trailing byte" => [$valid . "\x00"];
		yield "zero layers" => [self::payload(chr(0) . $biome)];
		yield "three layers" => [self::payload(chr(3) . str_repeat(self::palette(0, [self::AIR_HASH]), 3) . $biome)];
		//7 bits would need 1024 words: supply them so that only the width is wrong
		yield "invalid bit width" => [self::payload(chr(1) . chr(7) . pack("vV", 1, self::AIR_HASH) . str_repeat("\x00", 4096) . $biome)];
		yield "unknown block hash" => [self::payload(chr(1) . self::palette(0, [0x12345678]) . $biome)];
		//index 3 fits in 2 bits, but the palette only has 3 entries
		yield "palette index out of range" => [self::payload(chr(1) . self::palette(0, [self::AIR_HASH]) . self::palette(2, [BiomeIds::OCEAN, BiomeIds::PLAINS, BiomeIds::DESERT], [3]))];
	}

	/**
	 * @dataProvider invalidPayloadProvider
	 */
	public function testDecodeInvalidPayload(string $payload) : void{
		$this->expectException(GenerationException::class);
		ChunkDecoder::decode($payload);
	}

	public function testOrphanedPopulationQueuesOneReplacement() : void{
		$reflection = new \ReflectionClass(World::class);
		$world = $reflection->newInstanceWithoutConstructor();
		$hash = World::chunkHash(-3, 5);
		$reflection->getProperty("activeChunkPopulationTasks")->setValue($world, [$hash => false]);
		$queue = new \SplQueue();
		$reflection->getProperty("chunkPopulationRequestQueue")->setValue($world, $queue);
		$loader = new class implements ChunkLoader{};
		$first = $world->orderChunkPopulation(-3, 5, $loader);
		self::assertFalse($first->isResolved());
		self::assertSame($first, $world->requestChunkPopulation(-3, 5, $loader));
		self::assertCount(1, $queue);
	}

	public function testIndependentPopulationTask() : void{
		if(!extension_loaded("worldgen")){
			self::markTestSkipped("Requires worldgen");
		}
		$id = PHP_INT_MAX;
		$results = [];
		$task = new PopulationTask($id, 0, 0, null, [], static function(Chunk $chunk, array $adjacent) use (&$results) : void{
			self::assertSame([], $adjacent);
			self::assertTrue($chunk->isPopulated());
			$results[] = $chunk;
		});
		ThreadLocalGeneratorContext::register(new ThreadLocalGeneratorContext(new VanillaEnd(self::SEED, ""), World::Y_MIN, World::Y_MAX), $id);
		try{
			$task->onRun();
			$task->onCompletion();
		}finally{
			ThreadLocalGeneratorContext::unregister($id);
		}
		self::assertCount(1, $results);
		self::assertNotNull($results[0]->getHighestBlockAt(8, 8));
	}

	public function testPopulationTaskPropagatesGenerationFailure() : void{
		$generator = new class(0, "") extends Generator{
			public function generateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{
				throw new GenerationException("test failure");
			}

			public function populateChunk(ChunkManager $world, int $chunkX, int $chunkZ) : void{

			}
		};
		$worldId = PHP_INT_MAX; //cannot collide with a real world ID

		$results = [];
		$task = new PopulationTask(
			$worldId,
			0,
			0,
			null,
			[World::chunkHash(1, 0) => null],
			static function(Chunk $centerChunk, array $adjacentChunks) : void{
				self::fail("A failed task must not return terrain");
			},
			static function(GenerationException $error) use (&$results) : void{
				$results[] = $error;
			}
		);

		ThreadLocalGeneratorContext::register(new ThreadLocalGeneratorContext($generator, World::Y_MIN, World::Y_MAX), $worldId);
		try{
			$task->onRun();
			$task->onCompletion();
		}finally{
			ThreadLocalGeneratorContext::unregister($worldId);
		}

		self::assertCount(1, $results);
		self::assertSame("test failure", $results[0]->getMessage());
	}
}
