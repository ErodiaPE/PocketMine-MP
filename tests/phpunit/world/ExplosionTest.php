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
use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\object\ItemEntity;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\world\format\Chunk;
use function array_keys;
use function array_sum;
use function count;
use function mt_srand;

/**
 * The expected values were measured on the official dedicated server 1.26.66, over 4 to 100 explosions each.
 */
final class ExplosionTest extends TestCase{

	protected function setUp() : void{
		mt_srand(1);
	}

	private static function world(?Block $fill, int $radius) : World{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$chunks = [];
		for($chunkX = -2; $chunkX <= 1; ++$chunkX){
			for($chunkZ = -2; $chunkZ <= 1; ++$chunkZ){
				$chunks[World::chunkHash($chunkX, $chunkZ)] = $chunk = new Chunk([], true);
				if($fill === null){
					continue;
				}
				for($x = 0; $x < 16; ++$x){
					for($z = 0; $z < 16; ++$z){
						for($y = 64 - $radius; $y <= 64 + $radius; ++$y){
							$chunk->setBlockStateId($x, $y, $z, $fill->getStateId());
						}
					}
				}
			}
		}
		foreach([
			"blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(),
			"chunks" => $chunks,
			"minY" => Dimension::OVERWORLD->getMinY(),
			"maxY" => Dimension::OVERWORLD->getMaxY(),
		] as $property => $value){
			(new \ReflectionProperty(World::class, $property))->setValue($world, $value);
		}
		return $world;
	}

	/** Includes the source block, which has to be air. */
	private static function destroyed(World $world, float $radius) : int{
		$world->getChunk(0, 0)?->setBlockStateId(0, 64, 0, Block::EMPTY_STATE_ID);
		$explosion = new Explosion(new Position(0.5, 64.5, 0.5, $world), $radius);
		$explosion->explodeA();
		return count($explosion->affectedBlocks) + 1;
	}

	/** @return iterable<string, array{Block, float, int, int}> */
	public static function craters() : iterable{
		yield "stone" => [VanillaBlocks::STONE(), 4, 27, 27];
		yield "stone hides larger explosions" => [VanillaBlocks::STONE(), 8, 27, 27];
		yield "stone with an even larger one" => [VanillaBlocks::STONE(), 20, 300, 350];
		yield "dirt" => [VanillaBlocks::DIRT(), 4, 230, 256];
		yield "dirt with a larger explosion" => [VanillaBlocks::DIRT(), 8, 1080, 1220];
		yield "glass" => [VanillaBlocks::GLASS(), 4, 295, 340];
		yield "end stone" => [VanillaBlocks::END_STONE(), 4, 23, 27];
		yield "obsidian" => [VanillaBlocks::OBSIDIAN(), 8, 1, 1];
		yield "water" => [VanillaBlocks::WATER(), 4, 1, 1];
	}

	#[DataProvider("craters")]
	public function testCraterSize(Block $block, float $radius, int $min, int $max) : void{
		$world = self::world($block, 12);
		for($i = 0; $i < 5; ++$i){
			$count = self::destroyed($world, $radius);
			self::assertGreaterThanOrEqual($min, $count);
			self::assertLessThanOrEqual($max, $count);
		}
	}

	public function testAirOnlyWeakensRaysOverDistance() : void{
		foreach([5 => true, 6 => true, 8 => false] as $distance => $reached){
			$world = self::world(null, 0);
			for($x = -2; $x <= 2; ++$x){
				for($y = 62; $y <= 66; ++$y){
					$world->getChunk($distance >> 4, $x >> 4)?->setBlockStateId($distance & 15, $y, $x & 15, VanillaBlocks::DIRT()->getStateId());
				}
			}
			$count = 0;
			for($i = 0; $i < 30; ++$i){
				$count += self::destroyed($world, 4) - 1;
			}
			self::assertSame($reached, $count > 0, "$distance blocks away");
		}
	}

	public function testDropsAreGroupedInStacks() : void{
		$world = new class extends World{
			/** @var int[] */
			public array $counts = [];

			/** @phpstan-ignore constructor.missingParentCall */
			public function __construct(){}

			public function dropItem(Vector3 $source, Item $item, ?Vector3 $motion = null, int $delay = 10) : ?ItemEntity{
				$this->counts[] = $item->getCount();
				return null;
			}

			public function __destruct(){}
		};
		$explosion = new Explosion(new Position(0, 64, 0, $world), 4);
		/** @var array<int, array{Item, Vector3}> $drops */
		$drops = [];
		$addDrop = new \ReflectionMethod($explosion, "addDrop");
		for($i = 0; $i < 40; ++$i){
			foreach([VanillaBlocks::DIRT()->asItem(), VanillaItems::DIAMOND_SWORD()] as $item){
				$addDrop->invokeArgs($explosion, [&$drops, $item, new Vector3(0, 64, 0)]);
			}
		}
		foreach($drops as [$item, ]){
			$world->dropItem(Vector3::zero(), $item);
		}
		self::assertSame(80, array_sum($world->counts));
		self::assertSame([16 => 2, 8 => 1, 1 => 40], [
			16 => count(array_keys($world->counts, 16, true)), 8 => count(array_keys($world->counts, 8, true)), 1 => count(array_keys($world->counts, 1, true))
		]);
	}
}
