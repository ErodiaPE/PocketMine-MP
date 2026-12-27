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
use pocketmine\scheduler\AsyncPool;
use pocketmine\scheduler\AsyncTask;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\generator\bridge\GenerationException;
use pocketmine\world\generator\hell\Nether;
use pocketmine\world\generator\normal\Normal;
use pocketmine\world\generator\PopulationTask;
use function array_key_exists;
use function array_map;
use function count;
use function igbinary_serialize;

final class AsyncGeneratorExecutor implements GeneratorExecutor{
	private static int $nextAsyncContextId = 1;

	private readonly \Logger $logger;

	/** @phpstan-var \Closure(int) : void */
	private readonly \Closure $workerStartHook;

	private readonly int $asyncContextId;
	private bool $parallelTerrain = false;

	/**
	 * @var true[]
	 * @phpstan-var array<int, true>
	 */
	private array $generatorRegisteredWorkers = [];

	public function __construct(
		\Logger $logger,
		private readonly AsyncPool $workerPool,
		private readonly GeneratorExecutorSetupParameters $setupParameters,
		?int $asyncContextId = null,
		private readonly bool $reserveWorker = false
	){
		$this->logger = new \PrefixedLogger($logger, "AsyncGeneratorExecutor");

		//TODO: we only allow setting this for PM5 because of PopulationTask uses in plugins
		$this->asyncContextId = $asyncContextId ?? self::$nextAsyncContextId++;

		$this->workerStartHook = function(int $workerId) : void{
			if(array_key_exists($workerId, $this->generatorRegisteredWorkers)){
				$this->logger->debug("Worker $workerId with previously registered generator restarted, flagging as unregistered");
				unset($this->generatorRegisteredWorkers[$workerId]);
			}
		};
		$this->workerPool->addWorkerStartHook($this->workerStartHook);
	}

	private function registerGeneratorToWorker(int $worker) : void{
		$this->logger->debug("Registering generator on worker $worker");
		$this->workerPool->submitTaskToWorker(new AsyncGeneratorRegisterTask($this->setupParameters, $this->asyncContextId), $worker);
		$this->generatorRegisteredWorkers[$worker] = true;
	}

	private function unregisterGenerator() : void{
		foreach($this->workerPool->getRunningWorkers() as $i){
			if(isset($this->generatorRegisteredWorkers[$i])){
				$this->workerPool->submitTaskToWorker(new AsyncGeneratorUnregisterTask($this->asyncContextId), $i);
			}
		}
		$this->generatorRegisteredWorkers = [];
	}

	/** @internal */
	public function setParallelTerrainEnabled(bool $enabled) : void{
		$this->parallelTerrain = $enabled;
	}

	/**
	 * Use only idle slots, including workers that have not yet started. A busy pool already
	 * parallelizes separate requests, and a partition must not stall behind unrelated work.
	 * @phpstan-return list<int>
	 */
	private function selectTerrainWorkers() : array{
		$limit = $this->workerPool->getSize() - (int) $this->reserveWorker;
		if($limit < 2){
			return [];
		}
		$queues = $this->workerPool->getTaskQueueSizes();
		$workers = [];
		for($i = 0; $i < $limit && count($workers) < 3; ++$i){
			if(($queues[$i] ?? 0) === 0){
				$workers[] = $i;
			}
		}
		return $workers;
	}

	public function populate(int $chunkX, int $chunkZ, ?Chunk $centerChunk, array $adjacentChunks, \Closure $onCompletion) : void{
		// Custom generators can observe both generation order and previously generated chunks.
		$class = $this->setupParameters->generatorClass;
		if($this->parallelTerrain && ($class === Normal::class || $class === Nether::class) &&
			count($adjacentChunks) === 8 && !array_key_exists(0, $adjacentChunks)){
			$chunks = [0 => $centerChunk] + $adjacentChunks;
			$missing = [];
			foreach($chunks as $hash => $chunk){
				if($chunk === null){
					$missing[] = $hash;
				}
			}
			if(count($missing) >= 3 && count($workers = $this->selectTerrainWorkers()) > 1){
				$snapshot = igbinary_serialize(array_map(static fn(?Chunk $c) => $c === null ? null : FastChunkSerializer::serializeTerrain($c), $chunks))
					?? throw new AssumptionFailedError("igbinary_serialize() returned null");
				/** @phpstan-var ThreadSafeArray<int, string> $generated */
				$generated = new ThreadSafeArray();
				foreach($workers as $part => $worker){
					$this->submit($worker, new ParallelPopulationTask(
						$this->asyncContextId, $chunkX, $chunkZ, $snapshot, $missing, $part, count($workers), $generated, $onCompletion
					));
				}
				return;
			}
		}

		$workerId = $this->reserveWorker ? $this->workerPool->selectWorkerForGeneration() : $this->workerPool->selectWorker();
		$this->submit($workerId, new PopulationTask(
			$this->asyncContextId,
			$chunkX,
			$chunkZ,
			$centerChunk,
			$adjacentChunks,
			$onCompletion,
			static function(GenerationException $error) use ($onCompletion) : void{
				$onCompletion($error, []);
			}
		));
	}

	private function submit(int $workerId, AsyncTask $task) : void{
		if(isset($this->generatorRegisteredWorkers[$workerId]) && !$this->workerPool->isWorkerRunning($workerId)){
			$this->logger->debug("Selected worker $workerId previously had generator registered, but is now offline");
			unset($this->generatorRegisteredWorkers[$workerId]);
		}
		if(!isset($this->generatorRegisteredWorkers[$workerId])){
			$this->registerGeneratorToWorker($workerId);
		}
		$this->workerPool->submitTaskToWorker($task, $workerId);
	}

	public function shutdown() : void{
		$this->unregisterGenerator();
		$this->workerPool->removeWorkerStartHook($this->workerStartHook);
	}
}
