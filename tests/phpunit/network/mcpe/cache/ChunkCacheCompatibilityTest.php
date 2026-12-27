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

namespace pocketmine\network\mcpe\cache;

use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\compression\Compressor;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\world\World;

final class ChunkCacheCompatibilityTest extends TestCase{
	public function testAxolotlOverrideAndLegacyPositionalBlobCache() : void{
		$pluginCache = new class extends ChunkCache{
			public function __construct(){}

			public static function getInstance(World $world, Compressor $compressor) : ChunkCache{
				return parent::getInstance($world, $compressor);
			}
		};
		$world = (new \ReflectionClass(World::class))->newInstanceWithoutConstructor();
		$compressor = ZlibCompressor::getInstance();
		$getInstance = new \ReflectionMethod(ChunkCache::class, "getInstance");
		try{
			$cache = ChunkCache::getInstance($world, $compressor);
			self::assertSame($cache, $pluginCache::getInstance($world, $compressor));
			self::assertSame($cache, $getInstance->invoke(null, $world, $compressor, false));

			$blobCache = ChunkCache::getInstanceForClient($world, $compressor, true);
			self::assertNotSame($cache, $blobCache);
			self::assertSame($blobCache, $getInstance->invoke(null, $world, $compressor, true));
		}finally{
			/** @var array<int, \Closure() : void> $unloadCallbacks */
			$unloadCallbacks = (new \ReflectionProperty(World::class, "unloadCallbacks"))->getValue($world);
			foreach($unloadCallbacks as $callback){
				$callback();
			}
		}
	}
}
