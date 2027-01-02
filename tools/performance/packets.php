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

use pmmp\encoding\ByteBufferWriter;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\network\mcpe\ChunkRequestTask;
use pocketmine\network\mcpe\compression\CompressBatchPromise;
use pocketmine\network\mcpe\compression\ZlibCompressor;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\types\DimensionIds;
use pocketmine\network\mcpe\serializer\ChunkSerializer;
use pocketmine\network\mcpe\serializer\PacketBatchEncoder;
use pocketmine\scheduler\AsyncPool;
use pocketmine\snooze\SleeperHandler;
use pocketmine\thread\ThreadSafeClassLoader;
use pocketmine\utils\MainLogger;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\PalettedBlockArray;
use pocketmine\world\format\SubChunk;

require ($argv[1] ?? dirname(__DIR__, 2)) . "/vendor/autoload.php";

function measurePackets(string $name, int $iterations, Closure $run) : void{
	$result = $run();
	memory_reset_peak_usage();
	$base = memory_get_usage();
	$run();
	$peak = memory_get_peak_usage() - $base;
	$samples = [];
	for($i = 0; $i < 7; ++$i){
		$start = hrtime(true);
		for($j = 0; $j < $iterations; ++$j){
			$run();
		}
		$samples[] = (hrtime(true) - $start) / 1000 / $iterations;
	}
	sort($samples);
	echo json_encode(["case" => $name, "us" => $samples[3], "peak" => $peak, "bytes" => strlen($result), "sha256" => hash("sha256", $result)], JSON_THROW_ON_ERROR) . PHP_EOL;
}

function measurePool(AsyncPool $pool, string $case, Chunk $chunk, ZlibCompressor $compressor, bool $cache) : void{
	$count = $case === "flat" ? 1024 : 128;
	$samples = [];
	for($round = 0; $round < 8; ++$round){
		$pending = [];
		$start = hrtime(true);
		for($i = 0; $i < $count; ++$i){
			$pending[] = $promise = new CompressBatchPromise();
			$pool->submitTaskToWorker(new ChunkRequestTask($i, 2, DimensionIds::OVERWORLD, $chunk, $promise, $compressor, $cache), 0);
		}
		while($pool->collectTasks()){
			usleep(50);
		}
		$elapsed = (hrtime(true) - $start) / 1000 / $count;
		$hash = hash_init("sha256");
		foreach($pending as $promise){
			hash_update($hash, $promise->getResult());
		}
		$digest = hash_final($hash);
		if($round === 0){
			$expected = $digest;
		}else{
			if($expected !== $digest){
				throw new RuntimeException("Inconsistent worker output");
			}
			$samples[] = $elapsed;
		}
	}
	sort($samples);
	echo json_encode(["case" => $case . ($cache ? ".cached" : ".batch"), "us" => $samples[3], "sha256" => $digest], JSON_THROW_ON_ERROR) . PHP_EOL;
}

$pool = null;
if(($argv[2] ?? "") === "--pool"){
	$pool = new AsyncPool(1, 1024, new ThreadSafeClassLoader(), new MainLogger(null, false, "Main", new DateTimeZone("UTC")), new SleeperHandler());
}
$translator = TypeConverter::getInstance()->getBlockTranslator();
$compressor = new ZlibCompressor(6, 256, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE);
$states = array_map(static fn(Block $b) => $b->getStateId(), [
	VanillaBlocks::STONE(), VanillaBlocks::DIRT(), VanillaBlocks::GOLD(), VanillaBlocks::SAND(),
	VanillaBlocks::GRASS(), VanillaBlocks::GRAVEL(), VanillaBlocks::GLASS(), VanillaBlocks::ICE()
]);
foreach(["flat", "mixed", "dense"] as $case){
	$chunk = new Chunk([], true);
	$rng = new Random\Randomizer(new Random\Engine\Mt19937(42));
	$top = match($case){
		"flat" => 0,
		"mixed" => 3,
		"dense" => 19
	};
	for($y = -4; $y <= $top; ++$y){
		$blocks = new PalettedBlockArray($states[0]);
		$biomes = new PalettedBlockArray(1);
		if($case === "mixed"){
			for($i = 0; $i < 128; ++$i){
				$blocks->set($rng->getInt(0, 15), $rng->getInt(0, 15), $rng->getInt(0, 15), $states[$rng->getInt(1, 3)]);
			}
		}elseif($case === "dense"){
			for($i = 0; $i < 4096; ++$i){
				$blocks->set($i >> 8, ($i >> 4) & 15, $i & 15, $states[$rng->getInt(0, 7)]);
				$biomes->set($i >> 8, ($i >> 4) & 15, $i & 15, $rng->getInt(1, 4));
			}
		}
		$chunk->setSubChunk($y, new SubChunk(Block::EMPTY_STATE_ID, [$blocks], $biomes));
	}
	if($pool !== null){
		measurePool($pool, $case, $chunk, $compressor, false);
		measurePool($pool, $case, $chunk, $compressor, true);
		continue;
	}
	$snapshot = FastChunkSerializer::serializeTerrain($chunk);
	measurePackets("$case.snapshot", 1000, static fn() => FastChunkSerializer::serializeTerrain($chunk));
	measurePackets("$case.payload", 500, static fn() => ChunkSerializer::serializeFullChunkFromTerrain($snapshot, DimensionIds::OVERWORLD, $translator, "")[1]);
	foreach([false, true] as $cache){
		measurePackets($case . ($cache ? ".cached" : ".batch"), $case === "flat" ? 300 : 40, static function() use ($chunk, $compressor, $cache) : string{
			$promise = new CompressBatchPromise();
			$task = new ChunkRequestTask(1, 2, DimensionIds::OVERWORLD, $chunk, $promise, $compressor, $cache);
			$task->onRun();
			$task->onCompletion();
			return $promise->getResult();
		});
	}
}
if($pool !== null){
	$pool->shutdown();
	exit(0);
}
foreach([[1, 512], [1, 32768], [1, 262144], [1, 1048576], [4, 32768], [16, 65536]] as [$count, $len]){
	$buffers = array_fill(0, $count, str_repeat("a", $len));
	$run = class_exists(PacketBatchEncoder::class) ?
		static fn() => PacketBatchEncoder::encodeRaw($buffers) :
		static function() use ($buffers) : string{
			$writer = new ByteBufferWriter();
			PacketBatch::encodeRaw($writer, $buffers);
			return $writer->getData();
		};
	measurePackets("frame.$count.$len", min(20000, intdiv(67108864, $count * $len)), $run);
}
