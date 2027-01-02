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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\AxisAlignedBB;
use pocketmine\utils\Random;
use pocketmine\world\format\Chunk;
use function array_map;
use function blast_exposure;
use function blast_rays;
use function count;
use function mt_srand;
use function range;
use const INF;
use const NAN;

/**
 * Compares the blast extension with the PHP implementation, which Explosion uses without it.
 */
#[RequiresPhpExtension('blast')]
final class NativeBlastTest extends TestCase{

	private static function randomWorld(Random $random) : World{
		$blocks = [
			VanillaBlocks::AIR(), VanillaBlocks::STONE(), VanillaBlocks::DIRT(), VanillaBlocks::GLASS(), VanillaBlocks::WATER(), VanillaBlocks::OBSIDIAN(),
			VanillaBlocks::BEDROCK(), VanillaBlocks::OAK_SLAB(), VanillaBlocks::OAK_FENCE(), VanillaBlocks::OAK_STAIRS(), VanillaBlocks::TORCH(),
			VanillaBlocks::CHEST(), VanillaBlocks::SNOW_LAYER(), VanillaBlocks::LADDER()
		];
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$chunks = [];
		for($chunkX = -2; $chunkX <= 1; ++$chunkX){
			for($chunkZ = -2; $chunkZ <= 1; ++$chunkZ){
				if($random->nextBoundedInt(8) === 0){
					continue; //not loaded
				}
				$chunks[World::chunkHash($chunkX, $chunkZ)] = $chunk = new Chunk([], true);
				for($i = 0, $amount = $random->nextBoundedInt(6000); $i < $amount; ++$i){
					$x = $random->nextBoundedInt(16);
					//also at both ends of the world
					$y = [$random->nextRange(40, 85), $random->nextRange(-64, -40), $random->nextRange(300, 319)][$random->nextBoundedInt(6) % 3];
					$z = $random->nextBoundedInt(16);
					$chunk->setBlockStateId($x, $y, $z, $blocks[$random->nextBoundedInt(count($blocks))]->getStateId());
					if($random->nextBoundedInt(10) === 0){
						$chunk->getSubChunk($y >> 4)->setExtraBlockStateId($x, $y & 15, $z, VanillaBlocks::WATER()->getStateId());
					}
				}
			}
		}
		foreach([
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"chunks" => $chunks,
			"dimension" => Dimension::OVERWORLD,
			"minY" => Dimension::OVERWORLD->getMinY(),
			"maxY" => Dimension::OVERWORLD->getMaxY(),
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
		}
		return $world;
	}

	/** @return list<array{int}> */
	public static function seeds() : array{
		return array_map(fn(int $seed) => [$seed], range(1, 24));
	}

	#[DataProvider("seeds")]
	public function testMatchesPhp(int $seed) : void{
		$random = new Random($seed);
		$world = self::randomWorld($random);
		$registry = RuntimeBlockStateRegistry::getInstance();
		for($i = 0; $i < 6; ++$i){
			$y = [64, -60, 317][$i % 3] + $random->nextSignedFloat() * 4;
			$source = new Position($random->nextSignedFloat() * 16, $i === 0 ? 64.0 : $y, $i === 0 ? 0.0 : $random->nextSignedFloat() * 16, $world);
			$radius = 0.5 + $random->nextFloat() * 9;
			$explosion = new Explosion($source, $radius);
			$loader = (new \ReflectionMethod($explosion, "loadSection"))->getClosure($explosion);

			foreach([false, true] as $includeAir){
				mt_srand($seed);
				$expected = (new \ReflectionMethod($explosion, "castRays"))->invoke($explosion, $includeAir);
				mt_srand($seed);
				self::assertSame($expected, blast_rays($source->x, $source->y, $source->z, $radius, $world->getMinY(), $world->getMaxY(), Block::EMPTY_STATE_ID, $includeAir, $registry->blastResistance, $loader));
			}

			$expected = [];
			$boxes = [];
			for($j = 0; $j < 12; ++$j){
				$x = $source->x + $random->nextSignedFloat() * $radius * 2;
				$y = $source->y + $random->nextSignedFloat() * $radius * 2;
				$z = $source->z + $random->nextSignedFloat() * $radius * 2;
				if($j === 0){ //at the source
					[$x, $y, $z] = [$source->x, $source->y, $source->z];
				}
				$width = [0.25, 0.6, 0.98, 1.4][$j % 4];
				$bb = new AxisAlignedBB($x - $width / 2, $y, $z - $width / 2, $x + $width / 2, $y + $width * 2, $z + $width / 2);
				$expected[] = (new \ReflectionMethod($explosion, "getExposure"))->invoke($explosion, $bb);
				$boxes = [...$boxes, $bb->minX, $bb->minY, $bb->minZ, $bb->maxX, $bb->maxY, $bb->maxZ];
			}
			self::assertSame($expected, blast_exposure(
				$source->x, $source->y, $source->z, $world->getMinY(), $world->getMaxY(), $boxes, $registry->collisionInfo, $loader,
				fn(int $x, int $y, int $z) => array_map(
					fn(AxisAlignedBB $bb) => [$bb->minX, $bb->minY, $bb->minZ, $bb->maxX, $bb->maxY, $bb->maxZ],
					$world->getBlockAt($x, $y, $z)->getCollisionBoxes()
				)
			));
		}
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalidSections() : iterable{
		yield "empty" => [[]];
		yield "short words" => [[1, "abc", [1, 2]]];
		yield "no palette" => [[0, "", []]];
		yield "too many bits" => [[17, "", [1]]];
		yield "wrong types" => [["0", 1, 2]];
	}

	#[DataProvider("invalidSections")]
	public function testRejectsInvalidSections(mixed $section) : void{
		$this->expectException(\ValueError::class);
		blast_rays(0, 64, 0, 4, -64, 320, 0, false, [], fn() => $section);
	}

	public function testRejectsInvalidSizes() : void{
		foreach([[NAN, 4.0], [INF, 4.0], [0.0, NAN], [0.0, INF], [0.0, 513.0], [0.0, 0.0], [1e300, 4.0]] as [$x, $radius]){
			try{
				blast_rays($x, 64, 0, $radius, -64, 320, 0, false, [], fn() => null);
				self::fail("Accepted $x and $radius");
			}catch(\ValueError){
			}
			try{
				blast_exposure($x, 64, 0, -64, 320, [$radius], [], fn() => null, fn() => []);
				self::fail("Accepted an incomplete box");
			}catch(\ValueError){
			}
		}
		self::assertSame([], blast_exposure(0, 64, 0, -64, 320, [], [], fn() => null, fn() => []));
	}

	public function testPropagatesCallbackExceptions() : void{
		$section = [0, "", [1]];
		foreach([
			fn() => blast_rays(0, 64, 0, 4, -64, 320, 0, false, [], fn() => throw new \RuntimeException("expected")),
			fn() => blast_exposure(0, 64, 0, -64, 320, [1, 64, 1, 2, 65, 2], [], fn() => throw new \RuntimeException("expected"), fn() => []),
			fn() => blast_exposure(0, 64, 0, -64, 320, [1, 64, 1, 2, 65, 2], [], fn() => $section, fn() => throw new \RuntimeException("expected")),
		] as $call){
			try{
				$call();
				self::fail("The exception was lost");
			}catch(\RuntimeException $e){
				self::assertSame("expected", $e->getMessage());
			}
		}
	}
}
