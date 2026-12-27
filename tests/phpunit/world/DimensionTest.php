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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\utils\Filesystem;
use pocketmine\world\format\io\data\BaseNbtWorldData;
use pocketmine\world\format\io\data\BedrockWorldData;
use pocketmine\world\format\io\data\JavaWorldData;
use pocketmine\world\format\io\exception\CorruptedWorldException;
use pocketmine\world\generator\bridge\VanillaEnd;
use pocketmine\world\generator\bridge\VanillaNether;
use pocketmine\world\generator\hell\Nether;
use pocketmine\world\generator\VoidGenerator;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class DimensionTest extends TestCase{

	/** @return \Generator<string, array{Dimension, DimensionIds::*, int, int}> */
	public static function protocolDimensions() : \Generator{
		yield "overworld" => [Dimension::OVERWORLD, DimensionIds::OVERWORLD, -4, 19];
		yield "nether" => [Dimension::NETHER, DimensionIds::NETHER, 0, 7];
		yield "end" => [Dimension::THE_END, DimensionIds::THE_END, 0, 15];
	}

	/** @phpstan-param DimensionIds::* $protocolId */
	#[DataProvider('protocolDimensions')]
	public function testDimensionMatchesProtocol(Dimension $dimension, int $protocolId, int $minSection, int $maxSection) : void{
		self::assertSame($protocolId, $dimension->value);
		self::assertSame([$minSection, $maxSection], ChunkSerializer::getDimensionChunkBounds($protocolId));
	}

	public function testUnregisteredGeneratorCanResolveSpawnBeforeRegistration() : void{
		$generator = new class(0, "") extends VoidGenerator{};
		$options = WorldCreationOptions::create()->setGeneratorClass($generator::class)->setDimension(Dimension::THE_END);
		self::assertEquals(new Vector3(0, 64, 0), $options->getSpawnPosition());
	}

	public function testNativeGeneratorDimensionsAndSpawn() : void{
		foreach([VanillaNether::class => Dimension::NETHER, VanillaEnd::class => Dimension::THE_END] as $class => $dimension){
			$options = WorldCreationOptions::create()->setGeneratorClass($class);
			self::assertSame($dimension, $options->getDimension());
			self::assertEquals(new Vector3(0, 64, 0), $options->getSpawnPosition());
		}
	}

	public function testVoidSpawnHasNoPlatformInEveryDimension() : void{
		$options = WorldCreationOptions::create()->setGeneratorClass(VoidGenerator::class);
		$generator = new VoidGenerator($options->getSeed(), "");
		foreach(Dimension::cases() as $dimension){
			$spawn = $options->setDimension($dimension)->getSpawnPosition();
			$world = new SimpleChunkManager($dimension->getMinY(), $dimension->getMaxY());
			$generator->generateChunk($world, 0, 0);
			self::assertEquals(new Vector3(0, 64, 0), $spawn);
			self::assertSame(VanillaBlocks::AIR()->getTypeId(), $world->getBlockAt(0, $dimension->getMinY(), 0)->getTypeId());
		}
		$custom = new Vector3(25, 30, 40);
		self::assertSame($custom, $options->setSpawnPosition($custom)->getSpawnPosition());
	}

	/** @return \Generator<string, array{mixed, ?Dimension}> */
	public static function configValues() : \Generator{
		yield "overworld name" => ["oVeRwOrLd", Dimension::OVERWORLD];
		yield "nether name" => ["NETHER", Dimension::NETHER];
		yield "end name" => ["end", Dimension::THE_END];
		yield "end alias" => ["THE_END", Dimension::THE_END];
		yield "numeric ID" => [1, Dimension::NETHER];
		yield "numeric string" => ["2", Dimension::THE_END];
		yield "unknown name" => ["sky", null];
		yield "unknown ID" => [3, null];
		yield "missing value" => [null, null];
		yield "boolean" => [true, null];
		yield "float" => [1.0, null];
		yield "array" => [[1], null];
	}

	#[DataProvider('configValues')]
	public function testDimensionFromConfig(mixed $value, ?Dimension $expected) : void{
		self::assertSame($expected, Dimension::fromConfig($value));
	}

	public function testWorldCreationOptionsInferNetherFromGenerator() : void{
		$options = WorldCreationOptions::create();
		self::assertSame(Dimension::OVERWORLD, $options->getDimension());
		self::assertSame(Dimension::NETHER, $options->setGeneratorClass(Nether::class)->getDimension());
	}

	public function testExplicitDimensionOverridesGeneratorInEitherOrder() : void{
		$options = WorldCreationOptions::create()->setGeneratorClass(Nether::class);
		self::assertSame($options, $options->setDimension(Dimension::OVERWORLD));
		self::assertSame(Dimension::OVERWORLD, $options->getDimension());

		$options = WorldCreationOptions::create()->setDimension(Dimension::THE_END)->setGeneratorClass(Nether::class);
		self::assertSame(Dimension::THE_END, $options->getDimension());
	}

	/** @return \Generator<string, array{\Closure(string, string, WorldCreationOptions) : void, \Closure(string) : BaseNbtWorldData}> */
	public static function worldDataFactories() : \Generator{
		yield "Bedrock" => [BedrockWorldData::generate(...), static fn(string $path) => new BedrockWorldData($path)];
		yield "Java" => [JavaWorldData::generate(...), static fn(string $path) => new JavaWorldData($path)];
	}

	/**
	 * @param \Closure(string, string, WorldCreationOptions) : void $generate
	 * @param \Closure(string) : BaseNbtWorldData                   $load
	 */
	#[DataProvider('worldDataFactories')]
	public function testDimensionSurvivesSavingAndReloadingWorldData(\Closure $generate, \Closure $load) : void{
		$directory = Path::join(sys_get_temp_dir(), "pmmp-dimension-" . bin2hex(random_bytes(8)));
		self::assertTrue(mkdir($directory));
		try{
			$generate($directory, "test", WorldCreationOptions::create()->setDimension(Dimension::THE_END));
			$levelDat = Path::join($directory, "level.dat");
			$worldData = $load($levelDat);
			self::assertSame(Dimension::THE_END, $worldData->getDimension());
			$worldData->setTime(42);
			$worldData->save();

			$reloaded = $load($levelDat);
			self::assertSame(Dimension::THE_END, $reloaded->getDimension());
			self::assertSame(42, $reloaded->getTime());

			$reloaded->getCompoundTag()->removeTag("PMDimension");
			$reloaded->save();
			self::assertNull($load($levelDat)->getDimension());

			$reloaded->getCompoundTag()->setInt("PMDimension", 42);
			$reloaded->save();
			$this->expectException(CorruptedWorldException::class);
			$load($levelDat);
		}finally{
			Filesystem::recursiveUnlink($directory);
		}
	}
}
