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

use pocketmine\math\Vector3;
use pocketmine\network\mcpe\ChunkRequestTask;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\Compressor;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\world\ChunkListener;
use pocketmine\world\ChunkListenerNoOpTrait;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function func_get_arg;
use function func_num_args;
use function is_bool;
use function is_string;
use function spl_object_id;
use function strlen;

/**
 * This class is used by the current MCPE protocol system to store cached chunk packets for fast resending.
 */
class ChunkCache implements ChunkListener{
	/** @var self[][] */
	private static array $instances = [];

	/**
	 * Keep the two-parameter declaration required by Axolotl plugin overrides.
	 * Erodia callers passing a third positional argument still get a separate blob cache.
	 */
	public static function getInstance(World $world, Compressor $compressor) : self{
		$clientCache = func_num_args() > 2 ? func_get_arg(2) : false;
		if(!is_bool($clientCache)){
			throw new \TypeError("Expected a boolean for the client cache flag");
		}
		return self::getInstanceForClient($world, $compressor, $clientCache);
	}

	/** @internal */
	public static function getInstanceForClient(World $world, Compressor $compressor, bool $clientCache) : self{
		$worldId = spl_object_id($world);
		$compressorId = spl_object_id($compressor);
		$cacheId = $compressorId . ($clientCache ? ":blobs" : "");
		if(!isset(self::$instances[$worldId])){
			self::$instances[$worldId] = [];
			$world->addOnUnloadCallback(static function() use ($worldId) : void{
				foreach(self::$instances[$worldId] as $cache){
					$cache->caches = [];
					$cache->pendingRestarts = [];
				}
				unset(self::$instances[$worldId]);
				\GlobalLogger::get()->debug("Destroyed chunk packet caches for world#$worldId");
			});
		}
		if(!isset(self::$instances[$worldId][$cacheId])){
			\GlobalLogger::get()->debug("Created new chunk packet cache (world#$worldId, compressor#$cacheId)");
			self::$instances[$worldId][$cacheId] = new self($world, $compressor, clientCache: $clientCache);
		}
		return self::$instances[$worldId][$cacheId];
	}

	public static function pruneCaches() : void{
		foreach(self::$instances as $compressorMap){
			foreach($compressorMap as $chunkCache){
				foreach($chunkCache->caches as $chunkHash => $promise){
					if(is_string($promise)){
						//Do not clear promises that are not yet fulfilled; they will have requesters waiting on them
						unset($chunkCache->caches[$chunkHash]);
					}
				}
			}
		}
	}

	/**
	 * @var CompressBatchPromise[]|string[]
	 * @phpstan-var array<int, CompressBatchPromise|string>
	 */
	private array $caches = [];

	/** @var array<int, CompressBatchPromise> */
	private array $pendingRestarts = [];

	private int $hits = 0;
	private int $misses = 0;

	/**
	 * @phpstan-param DimensionIds::* $dimensionId
	 */
	private function __construct(
		private World $world,
		private Compressor $compressor,
		private int $dimensionId = DimensionIds::OVERWORLD,
		private bool $clientCache = false
	){}

	private function prepareChunkAsync(int $chunkX, int $chunkZ, int $chunkHash, ?CompressBatchPromise $promise = null) : CompressBatchPromise{
		$this->world->registerChunkListener($this, $chunkX, $chunkZ);
		$chunk = $this->world->getChunk($chunkX, $chunkZ);
		if($chunk === null){
			throw new \InvalidArgumentException("Cannot request an unloaded chunk");
		}
		++$this->misses;

		$this->world->timings->syncChunkSendPrepare->startTiming();
		try{
			if($promise === null){
				$promise = new CompressBatchPromise();
				$promise->onResolve(function(CompressBatchPromise $promise) use ($chunkHash) : void{
					//the promise may have been discarded or replaced if the chunk was unloaded or modified in the meantime
					if(($this->caches[$chunkHash] ?? null) === $promise){
						$this->caches[$chunkHash] = $promise->getResult();
					}
				});
			}

			$this->world->getServer()->getAsyncPool()->submitTask(
				new ChunkRequestTask(
					$chunkX,
					$chunkZ,
					$this->dimensionId,
					$chunk,
					$promise,
					$this->compressor,
					$this->clientCache
				)
			);
			$this->caches[$chunkHash] = $promise;

			return $promise;
		}finally{
			$this->world->timings->syncChunkSendPrepare->stopTiming();
		}
	}

	/**
	 * Requests asynchronous preparation of the chunk at the given coordinates.
	 *
	 * @return CompressBatchPromise|string Compressed chunk packet, or a promise for one to be resolved asynchronously.
	 */
	public function request(int $chunkX, int $chunkZ) : CompressBatchPromise|string{
		$chunkHash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->caches[$chunkHash])){
			++$this->hits;
			return $this->caches[$chunkHash];
		}

		return $this->prepareChunkAsync($chunkX, $chunkZ, $chunkHash);
	}

	/** @internal Submit at most one replacement per chunk at the end of the tick. */
	public static function flushPendingRestarts() : void{
		foreach(self::$instances as $compressorMap){
			foreach($compressorMap as $cache){
				foreach($cache->pendingRestarts as $hash => $promise){
					World::getXZ($hash, $x, $z);
					unset($cache->pendingRestarts[$hash]);
					$cache->prepareChunkAsync($x, $z, $hash, $promise);
				}
			}
		}
	}

	private function destroy(int $chunkX, int $chunkZ) : void{
		$hash = World::chunkHash($chunkX, $chunkZ);
		if(isset($this->pendingRestarts[$hash])){
			// Snapshot while still loaded. Existing requesters must complete even after eviction.
			$promise = $this->pendingRestarts[$hash];
			unset($this->pendingRestarts[$hash]);
			$this->prepareChunkAsync($chunkX, $chunkZ, $hash, $promise);
		}
		unset($this->caches[$hash]);
	}

	use ChunkListenerNoOpTrait {
		//force overriding of these
		onChunkChanged as private;
		onBlockChanged as private;
		onChunkUnloaded as private;
	}

	/**
	 * @see ChunkListener::onChunkChanged()
	 */
	public function onChunkChanged(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$hash = World::chunkHash($chunkX, $chunkZ);
		$existing = $this->caches[$hash] ?? null;
		if(is_string($existing)){
			unset($this->caches[$hash]);
		}elseif($existing !== null && !isset($this->pendingRestarts[$hash])){
			$existing->cancel();
			$replacement = new CompressBatchPromise();
			// Transfer the cache callback and all requesters once, including across successive ticks.
			$replacement->onResolve(...$existing->getResolveCallbacks());
			$this->pendingRestarts[$hash] = $this->caches[$hash] = $replacement;
		}
	}

	/**
	 * @see ChunkListener::onBlockChanged()
	 */
	public function onBlockChanged(Vector3 $block) : void{
		//FIXME: requesters will still receive this chunk after it's been dropped, but we can't mark this for a simple
		//sync here because it can spam the worker pool
		$this->destroy($block->getFloorX() >> Chunk::COORD_BIT_SIZE, $block->getFloorZ() >> Chunk::COORD_BIT_SIZE);
	}

	/**
	 * @see ChunkListener::onChunkUnloaded()
	 */
	public function onChunkUnloaded(int $chunkX, int $chunkZ, Chunk $chunk) : void{
		$this->destroy($chunkX, $chunkZ);
		$this->world->unregisterChunkListener($this, $chunkX, $chunkZ);
	}

	/**
	 * Returns the number of bytes occupied by the cache data in this cache. This does not include the size of any
	 * promises referenced by the cache.
	 */
	public function calculateCacheSize() : int{
		$result = 0;
		foreach($this->caches as $cache){
			if(is_string($cache)){
				$result += strlen($cache);
			}
		}
		return $result;
	}

	/**
	 * Returns the percentage of requests to the cache which resulted in a cache hit.
	 */
	public function getHitPercentage() : float{
		$total = $this->hits + $this->misses;
		return $total > 0 ? $this->hits / $total : 0.0;
	}
}
