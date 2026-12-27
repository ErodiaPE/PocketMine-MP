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

use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\scheduler\AsyncTask;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\io\FastChunkSerializer;
use pocketmine\world\format\LightArray;
use pocketmine\world\SimpleChunkManager;
use pocketmine\world\utils\SubChunkExplorer;
use pocketmine\world\World;
use function array_values;
use function chunklight_calculate;
use function function_exists;
use function pack;
use function substr;
use function unpack;

class LightPopulationTask extends AsyncTask{
	private const TLS_KEY_COMPLETION_CALLBACK = "onCompletion";
	private const LIGHT_ARRAY_BYTES = (Chunk::EDGE_LENGTH ** 3) >> 1;

	public string $chunk;

	private bool $hasExtraBlockLayers = false;

	private string $resultHeightMap;
	private string $resultSkyLightArrays;
	private string $resultBlockLightArrays;

	/**
	 * @phpstan-param \Closure(array<int, LightArray> $blockLight, array<int, LightArray> $skyLight, non-empty-list<int> $heightMap) : void $onCompletion
	 */
	public function __construct(Chunk $chunk, \Closure $onCompletion){
		$this->chunk = FastChunkSerializer::serializeTerrain($chunk);
		foreach($chunk->getSubChunks() as $section){
			if(isset($section->getBlockLayersReadOnly()[1])){
				$this->hasExtraBlockLayers = true;
				break;
			}
		}
		$this->storeLocal(self::TLS_KEY_COMPLETION_CALLBACK, $onCompletion);
	}

	public function onRun() : void{
		$blockFactory = RuntimeBlockStateRegistry::getInstance();
		if(!$this->hasExtraBlockLayers && function_exists('chunklight_calculate')){
			$result = chunklight_calculate(
				$this->chunk,
				Chunk::MIN_SUBCHUNK_INDEX,
				Chunk::MAX_SUBCHUNK_INDEX,
				$blockFactory->lightFilter,
				$blockFactory->light,
				$blockFactory->blocksDirectSkyLight
			);
			if($result !== null){ //null means that the chunk has missing or unordered subchunks
				[$this->resultHeightMap, $this->resultSkyLightArrays, $this->resultBlockLightArrays] = $result;
				return;
			}
		}

		$chunk = FastChunkSerializer::deserializeTerrain($this->chunk);

		$manager = new SimpleChunkManager(World::Y_MIN, World::Y_MAX);
		$manager->setChunk(0, 0, $chunk);

		foreach([
			"Block" => new BlockLightUpdate(new SubChunkExplorer($manager), $blockFactory->lightFilter, $blockFactory->light),
			"Sky" => new SkyLightUpdate(new SubChunkExplorer($manager), $blockFactory->lightFilter, $blockFactory->blocksDirectSkyLight),
		] as $name => $update){
			$update->recalculateChunk(0, 0);
			$update->execute();
		}

		$chunk->setLightPopulated();

		// Workers share the host byte order. Signed shorts preserve negative heights.
		$this->resultHeightMap = pack("s*", ...$chunk->getHeightMapArray());
		$sky = "";
		$block = "";
		foreach($chunk->getSubChunks() as $subChunk){
			$sky .= self::encodeLightArray($subChunk->getBlockSkyLightArray());
			$block .= self::encodeLightArray($subChunk->getBlockLightArray());
		}
		$this->resultSkyLightArrays = $sky;
		$this->resultBlockLightArrays = $block;
	}

	private static function encodeLightArray(LightArray $light) : string{
		return match(true){
			$light->isUniform(0) => "\x00",
			$light->isUniform(15) => "\x0f",
			default => "\xff" . $light->getData(),
		};
	}

	/** @return array<int, LightArray> */
	private static function decodeLightArrays(string $payload) : array{
		$arrays = [];
		$offset = 0;
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y <= Chunk::MAX_SUBCHUNK_INDEX; ++$y){
			$tag = $payload[$offset++];
			if($tag === "\xff"){
				$arrays[$y] = new LightArray(substr($payload, $offset, self::LIGHT_ARRAY_BYTES));
				$offset += self::LIGHT_ARRAY_BYTES;
			}else{
				$arrays[$y] = LightArray::fill($tag === "\x00" ? 0 : 15);
			}
		}
		return $arrays;
	}

	public function onCompletion() : void{
		$heights = unpack("s*", $this->resultHeightMap);
		if($heights === false){
			throw new \UnexpectedValueException("Invalid height map");
		}
		/**
		 * @var int[] $heightMapArray
		 * @phpstan-var non-empty-list<int> $heightMapArray
		 */
		$heightMapArray = array_values($heights);

		$skyLightArrays = self::decodeLightArrays($this->resultSkyLightArrays);
		$blockLightArrays = self::decodeLightArrays($this->resultBlockLightArrays);

		/**
		 * @var \Closure
		 * @phpstan-var \Closure(array<int, LightArray> $blockLight, array<int, LightArray> $skyLight, non-empty-list<int> $heightMap) : void
		 */
		$callback = $this->fetchLocal(self::TLS_KEY_COMPLETION_CALLBACK);
		$callback($blockLightArrays, $skyLightArrays, $heightMapArray);
	}
}
