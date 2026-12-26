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

namespace pocketmine\network;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\cache\ChunkCache;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;

final class ChunkCacheTest extends TestCase{
	public function testRepeatedInvalidationTransfersWaitersOnce() : void{
		$cache = (new \ReflectionClass(ChunkCache::class))->newInstanceWithoutConstructor();
		$first = new CompressBatchPromise();
		(new \ReflectionProperty(ChunkCache::class, "caches"))->setValue($cache, [World::chunkHash(-1, 2) => $first]);
		/** @var \ArrayObject<int, string> $received */
		$received = new \ArrayObject();
		$record = static function(CompressBatchPromise $promise) use ($received) : void{
			$received[] = $promise->getResult();
		};
		$first->onResolve($record);
		$chunk = new Chunk([], true);
		$cache->onChunkChanged(-1, 2, $chunk);
		$next = $cache->request(-1, 2);
		self::assertInstanceOf(CompressBatchPromise::class, $next);
		$next->onResolve($record);
		$cache->onChunkChanged(-1, 2, $chunk);
		self::assertSame($next, $cache->request(-1, 2));
		$first->resolve("obsolete");
		self::assertSame([], $received->getArrayCopy());
		$next->resolve("latest");
		self::assertSame(["latest", "latest"], $received->getArrayCopy());
	}
}
