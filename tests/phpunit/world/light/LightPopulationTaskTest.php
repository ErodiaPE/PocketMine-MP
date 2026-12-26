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

use PHPUnit\Framework\TestCase;
use pocketmine\block\VanillaBlocks;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\LightArray;
use pocketmine\world\World;
use function array_fill;
use function array_keys;
use function range;

final class LightPopulationTaskTest extends TestCase{

	/**
	 * @return array{array<int, LightArray>, array<int, LightArray>, non-empty-list<int>}
	 */
	private static function runTask(Chunk $chunk) : array{
		/** @var \ArrayObject<int, array{array<int, LightArray>, array<int, LightArray>, non-empty-list<int>}> $results */
		$results = new \ArrayObject();
		$task = new LightPopulationTask($chunk, static function(array $block, array $sky, array $heights) use ($results) : void{
			$results->append([$block, $sky, $heights]);
		});
		$task->onRun();
		self::assertCount(0, $results);
		$task->onCompletion();
		self::assertCount(1, $results);
		$result = $results[0];
		self::assertNotNull($result);
		[$block, $sky, $heights] = $result;
		$keys = range(Chunk::MIN_SUBCHUNK_INDEX, Chunk::MAX_SUBCHUNK_INDEX);
		self::assertSame($keys, array_keys($block));
		self::assertSame($keys, array_keys($sky));
		return [$block, $sky, $heights];
	}

	public function testEmptyTerrain() : void{
		[$block, $sky, $heights] = self::runTask(new Chunk([], true));
		self::assertSame(array_fill(0, Chunk::EDGE_LENGTH ** 2, World::Y_MIN), $heights);
		foreach($block as $array){
			self::assertTrue($array->isUniform(0));
		}
		foreach($sky as $array){
			self::assertTrue($array->isUniform(15));
		}

		$first = Chunk::MIN_SUBCHUNK_INDEX;
		$block[$first]->set(0, 0, 0, 1);
		$sky[$first]->set(0, 0, 0, 14);
		foreach(range($first + 1, Chunk::MAX_SUBCHUNK_INDEX) as $y){
			self::assertSame(0, $block[$y]->get(0, 0, 0));
			self::assertSame(15, $sky[$y]->get(0, 0, 0));
		}
	}

	public function testNonUniformLightAndSignedHeights() : void{
		$chunk = new Chunk([], true);
		$stone = VanillaBlocks::STONE()->getStateId();
		$chunk->setBlockStateId(8, -16, 8, VanillaBlocks::GLOWSTONE()->getStateId());
		$chunk->setBlockStateId(7, -16, 8, $stone);
		$chunk->setBlockStateId(3, 25, 11, $stone);

		[$block, $sky, $heights] = self::runTask($chunk);
		$expectedHeights = array_fill(0, Chunk::EDGE_LENGTH ** 2, World::Y_MIN);
		$expectedHeights[8 * Chunk::EDGE_LENGTH + 7] = -15;
		$expectedHeights[11 * Chunk::EDGE_LENGTH + 3] = 26;
		self::assertSame($expectedHeights, $heights);

		self::assertSame(15, $block[-1]->get(8, 0, 8));
		self::assertSame(14, $block[-2]->get(8, 15, 8));
		self::assertSame(0, $block[-1]->get(7, 0, 8));
		self::assertSame(0, $sky[1]->get(3, 9, 11));
		self::assertSame(15, $sky[1]->get(3, 10, 11));
		self::assertSame(14, $sky[1]->get(3, 8, 11));
		self::assertTrue($block[Chunk::MAX_SUBCHUNK_INDEX]->isUniform(0));
		self::assertTrue($sky[Chunk::MAX_SUBCHUNK_INDEX]->isUniform(15));
	}
}
