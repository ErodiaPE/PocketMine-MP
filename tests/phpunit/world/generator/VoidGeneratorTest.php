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
use pocketmine\data\bedrock\BiomeIds;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

class VoidGeneratorTest extends TestCase{

	/**
	 * @return int[][]
	 * @phpstan-return array<string, array{int, int}>
	 */
	public static function chunkProvider() : array{
		return [
			"origin" => [0, 0],
			"former platform, negative side" => [-1, -1],
			"former platform, positive side" => [1, 1],
			"former platform, mixed sides" => [-1, 1],
			"far away" => [100000, -100000]
		];
	}

	/**
	 * @dataProvider chunkProvider
	 */
	public function testChunkIsOnlyPlainsAir(int $chunkX, int $chunkZ) : void{
		[$chunk, ] = PopulationUtils::populateChunkWithAdjacents(World::Y_MIN, World::Y_MAX, new VoidGenerator(0, ""), $chunkX, $chunkZ, null, []);

		self::assertTrue($chunk->isPopulated());

		$subChunks = $chunk->getSubChunks();
		self::assertCount(Chunk::MAX_SUBCHUNKS, $subChunks);
		foreach($subChunks as $subChunk){
			self::assertTrue($subChunk->isEmptyFast());
			self::assertSame([BiomeIds::PLAINS], $subChunk->getBiomeArray()->getPalette());
		}
	}
}
