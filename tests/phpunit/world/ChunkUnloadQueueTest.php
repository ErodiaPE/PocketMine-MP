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

use PHPUnit\Framework\TestCase;
use function array_keys;
use function hrtime;

final class ChunkUnloadQueueTest extends TestCase{

	public function testRefreshMovesRequestBehindDueChunks() : void{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["unloadChunk", "isSpawnChunk"])->getMock();
		$world->method("isSpawnChunk")->willReturn(false);
		$queue = new \ReflectionProperty(World::class, "unloadQueue");
		$old = hrtime(true) - 31_000_000_000;
		$queue->setValue($world, [World::chunkHash(1, 0) => $old, World::chunkHash(2, 0) => $old]);
		$world->unloadChunkRequest(1, 0, false);
		$world->expects(self::exactly(2))->method("unloadChunk")->willReturn(true);

		$world->unloadChunks();
		$queued = $queue->getValue($world);
		self::assertIsArray($queued);
		self::assertSame([World::chunkHash(1, 0)], array_keys($queued));
		$world->unloadChunks(true);
		self::assertSame([], $queue->getValue($world));
	}
}
