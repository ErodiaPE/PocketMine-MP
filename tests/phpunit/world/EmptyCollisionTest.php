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
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\AxisAlignedBB;
use pocketmine\world\format\Chunk;
use function array_fill;

final class EmptyCollisionTest extends TestCase{
	public function testEmptyInteriorAndOverflowAtBoundary() : void{
		$world = $this->getMockBuilder(World::class)->disableOriginalConstructor()->onlyMethods(["getBlockAt"])->getMock();
		$chunk = new Chunk([], true);
		foreach(["minY" => -64, "maxY" => 320, "blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(), "chunks" => [World::chunkHash(-1, 0) => $chunk]] as $name => $value){
			(new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		}
		$inside = new AxisAlignedBB(-5, 6, 4, -4.1, 6.9, 4.9);
		self::assertSame([], $world->getBlockCollisionBoxes($inside));
		$chunk->setBlockStateId(11, 6, 4, VanillaBlocks::STONE()->getStateId());
		self::assertCount(1, $world->getBlockCollisionBoxes($inside));

		self::assertSame([], $world->getBlockCollisionBoxes(new AxisAlignedBB(-4.000001, 6, 4, -3.5, 6.9, 4.9)));

		$fence = VanillaBlocks::OAK_FENCE();
		$fence->position($world, -1, 15, 4);
		$chunk->setBlockStateId(15, 15, 4, $fence->getStateId());
		$world->method("getBlockAt")->willReturn($fence);
		self::assertNotEmpty($world->getBlockCollisionBoxes(new AxisAlignedBB(-0.6, 16, 4.4, -0.4, 16.2, 4.6)));
	}

	public function testCacheRefreshAndPartialEviction() : void{
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		foreach(["minY" => -64, "maxY" => 320, "blockStateRegistry" => RuntimeBlockStateRegistry::getInstance(), "chunks" => [0 => new Chunk([], true)]] as $name => $value){
			(new \ReflectionProperty(World::class, $name))->setValue($world, $value);
		}
		$world->getBlockAt(1, 2, 3);
		$world->getBlockAt(1, 2, 3, false);
		$size = new \ReflectionProperty(World::class, "blockCacheSize");
		self::assertSame(1, $size->getValue($world));
		$cache = new \ReflectionProperty(World::class, "blockCollisionBoxCache");
		$cache->setValue($world, [0 => array_fill(0, 16384, []), 1 => [[]]]);
		$world->clearCache();
		self::assertSame([1 => [[]]], $cache->getValue($world));
		$world->clearCache(true);
		self::assertSame([], $cache->getValue($world));
		self::assertSame(0, $size->getValue($world));
	}
}
