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

namespace pocketmine\world\generator\executor;

use pmmp\thread\ThreadSafeArray;
use pocketmine\scheduler\AsyncTask;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\generator\PopulationUtils;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\World;
use function array_map;
use function count;
use function igbinary_serialize;
use function igbinary_unserialize;

/**
 * Independent terrain generation followed by one ordered population pass. Only serialized terrain crosses threads.
 * @internal
 */
final class ParallelPopulationTask extends AsyncTask{
	private string $positions;
	private int $total;

	/**
	 * @param int[] $missing
	 * @phpstan-param list<int> $missing
	 * @phpstan-param ThreadSafeArray<int, string> $generated
	 * @phpstan-param \Closure(Chunk, array<int, Chunk>) : void $onCompletion
	 */
	public function __construct(
		private int $worldId,
		private int $chunkX,
		private int $chunkZ,
		private string $snapshot,
		array $missing,
		int $part,
		int $parts,
		private ThreadSafeArray $generated,
		\Closure $onCompletion
	){
		$this->total = count($missing);
		$positions = [];
		for($i = $part; $i < $this->total; $i += $parts){
			$positions[] = $missing[$i];
		}
		$this->positions = igbinary_serialize($positions) ?? throw new AssumptionFailedError("igbinary_serialize() returned null");
		$this->storeLocal("onCompletion", $onCompletion);
	}

	public function onRun() : void{
		$context = ThreadLocalGeneratorContext::fetch($this->worldId) ?? throw new AssumptionFailedError("Missing generator context");
		$generator = $context->getGenerator();
		$manager = new SimpleChunkManager($context->getWorldMinY(), $context->getWorldMaxY());
		/** @var int[] $positions */
		$positions = igbinary_unserialize($this->positions);
		$local = [];
		foreach($positions as $hash){
			World::getXZ($hash, $dx, $dz);
			$x = $this->chunkX + $dx;
			$z = $this->chunkZ + $dz;
			$manager->setChunk($x, $z, $chunk = new Chunk([], false));
			$generator->generateChunk($manager, $x, $z);
			$local[$hash] = $chunk;
		}

		// Publish one complete partition at a time. The last publisher does the population work;
		// no worker waits for a queued task, and no new work has to be scheduled during shutdown.
		$serialized = array_map(FastChunkSerializer::serializeTerrain(...), $local);
		$generated = $this->generated;
		$last = $generated->synchronized(function() use ($generated, $serialized) : bool{
			foreach($serialized as $hash => $bytes){
				$generated[$hash] = $bytes;
			}
			return count($generated) === $this->total;
		});
		if(!$last){
			return;
		}

		/** @var array<int, string|null> $snapshot */
		$snapshot = igbinary_unserialize($this->snapshot);
		$chunks = [];
		foreach($snapshot as $hash => $bytes){
			$chunk = $local[$hash] ?? FastChunkSerializer::deserializeTerrain($bytes ?? $generated[$hash] ?? throw new AssumptionFailedError("Missing terrain partition"));
			if($bytes !== null){
				$chunk->clearTerrainDirtyFlags();
			}
			$chunks[$hash] = $chunk;
		}
		$center = $chunks[0];
		unset($chunks[0]);
		[$center, $neighbours] = PopulationUtils::populateChunkWithAdjacents(
			$context->getWorldMinY(), $context->getWorldMaxY(), $generator, $this->chunkX, $this->chunkZ, $center, $chunks
		);
		$result = [0 => FastChunkSerializer::serializeTerrain($center)];
		foreach($neighbours as $hash => $chunk){
			if($chunk->isTerrainDirty()){
				$result[$hash] = FastChunkSerializer::serializeTerrain($chunk);
			}
		}
		$this->setResult($result);
	}

	public function onCompletion() : void{
		if($this->hasResult()){
			/** @var array<int, string> $result */
			$result = $this->getResult();
			$center = FastChunkSerializer::deserializeTerrain($result[0]);
			unset($result[0]);
			/** @phpstan-var \Closure(Chunk, array<int, Chunk>) : void $onCompletion */
			$onCompletion = $this->fetchLocal("onCompletion");
			$onCompletion($center, array_map(FastChunkSerializer::deserializeTerrain(...), $result));
		}
	}
}
