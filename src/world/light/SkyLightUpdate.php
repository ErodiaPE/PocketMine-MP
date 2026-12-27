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

use pocketmine\utils\AssumptionFailedError;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\HeightArray;
use pocketmine\world\format\LightArray;
use pocketmine\world\format\SubChunk;
use pocketmine\world\utils\SubChunkExplorer;
use pocketmine\world\utils\SubChunkExplorerStatus;
use pocketmine\world\World;
use function max;

class SkyLightUpdate extends LightUpdate{
	/**
	 * @param int[]  $lightFilters
	 * @param true[] $directSkyLightBlockers
	 * @phpstan-param array<int, int>  $lightFilters
	 * @phpstan-param array<int, true> $directSkyLightBlockers
	 */
	public function __construct(
		SubChunkExplorer $subChunkExplorer,
		array $lightFilters,
		private array $directSkyLightBlockers
	){
		parent::__construct($subChunkExplorer, $lightFilters);
	}

	protected function getCurrentLightArray() : LightArray{
		return $this->subChunkExplorer->currentSubChunk->getBlockSkyLightArray();
	}

	protected function setCurrentLightArray(LightArray $lightArray) : void{
		($this->subChunkExplorer->currentSubChunk ?? throw new AssumptionFailedError("A subchunk must be selected"))->setBlockSkyLightArray($lightArray);
	}

	protected function canUseNativePropagation() : bool{
		return static::class === self::class;
	}

	protected function getEffectiveLight(int $x, int $y, int $z) : int{
		if($y >= World::Y_MAX){
			$this->subChunkExplorer->invalidate();
			return 15;
		}
		return parent::getEffectiveLight($x, $y, $z);
	}

	public function recalculateNode(int $x, int $y, int $z) : void{
		if($this->subChunkExplorer->moveTo($x, $y, $z) === SubChunkExplorerStatus::INVALID){
			return;
		}
		$chunk = $this->subChunkExplorer->currentChunk ?? throw new AssumptionFailedError("A chunk must be selected");
		$section = $this->subChunkExplorer->currentSubChunk ?? throw new AssumptionFailedError("A subchunk must be selected");
		$lx = $x & SubChunk::COORD_MASK;
		$ly = $y & SubChunk::COORD_MASK;
		$lz = $z & SubChunk::COORD_MASK;

		// In Bedrock, water in layer 1 ends direct sunlight. Propagated light still uses the host's filter.
		$oldHeightMap = $chunk->getHeightMap($lx, $lz);

		$yPlusOne = $y + 1;

		if($yPlusOne === $oldHeightMap){ //Block changed directly beneath the heightmap. Check if a block was removed or changed to a different light-filter.
			$newHeightMap = $this->recalculateHeightMapColumn($chunk, $lx, $lz, $y >> SubChunk::COORD_BIT_SIZE);
			$chunk->setHeightMap($lx, $lz, $newHeightMap);
		}elseif($yPlusOne > $oldHeightMap){ //Block changed above the heightmap.
			if(isset($this->directSkyLightBlockers[$section->getBlockStateId($lx, $ly, $lz)]) ||
				isset($this->directSkyLightBlockers[$section->getExtraBlockStateId($lx, $ly, $lz)])){
				$chunk->setHeightMap($lx, $lz, $yPlusOne);
				$newHeightMap = $yPlusOne;
			}else{ //Block changed which has no effect on direct sky light, for example placing or removing glass.
				return;
			}
		}else{ //Block changed below heightmap
			$newHeightMap = $oldHeightMap;
		}

		if($newHeightMap >= $oldHeightMap){
			for($i = $y - 1; $i >= $oldHeightMap; --$i){
				$this->setAndUpdateLight($x, $i, $z, 0); //Remove all light beneath, adjacent recalculation will handle the rest.
			}

			//recalculate light for the placed block from its surroundings - this avoids having to check effective light during propagation
			$this->setAndUpdateLight($x, $y, $z, max(0, $this->getHighestAdjacentLight($x, $y, $z) - ($this->lightFilters[$section->getBlockStateId($lx, $ly, $lz)] ?? self::BASE_LIGHT_FILTER)));
		}else{ //Heightmap decrease, block changed or removed, add sky light
			for($i = $y; $i >= $newHeightMap; --$i){
				$this->setAndUpdateLight($x, $i, $z, 15);
			}
		}
	}

	public function recalculateChunk(int $chunkX, int $chunkZ) : int{
		if($this->subChunkExplorer->moveToChunk($chunkX, 0, $chunkZ) === SubChunkExplorerStatus::INVALID){
			throw new \InvalidArgumentException("Chunk $chunkX $chunkZ does not exist");
		}
		$chunk = $this->subChunkExplorer->currentChunk ?? throw new AssumptionFailedError("A chunk must be selected");

		$newHeightMap = $this->recalculateHeightMap($chunk);
		$chunk->setHeightMapArray($newHeightMap->getValues());

		//setAndUpdateLight() won't bother propagating from nodes that are already what we want to change them to, so we
		//have to avoid filling full light for any subchunk that contains a heightmap Y coordinate
		$highestHeightMapPlusOne = max($chunk->getHeightMapArray()) + 1;
		$lowestClearSubChunk = ($highestHeightMapPlusOne >> SubChunk::COORD_BIT_SIZE) + (($highestHeightMapPlusOne & SubChunk::COORD_MASK) !== 0 ? 1 : 0);
		for($y = Chunk::MIN_SUBCHUNK_INDEX; $y < $lowestClearSubChunk && $y <= Chunk::MAX_SUBCHUNK_INDEX; $y++){
			$chunk->getSubChunk($y)->setBlockSkyLightArray(LightArray::fill(0));
		}
		for($y = $lowestClearSubChunk; $y <= Chunk::MAX_SUBCHUNK_INDEX; $y++){
			$chunk->getSubChunk($y)->setBlockSkyLightArray(LightArray::fill(15));
		}

		$lightSources = 0;

		$baseX = $chunkX << Chunk::COORD_BIT_SIZE;
		$baseZ = $chunkZ << Chunk::COORD_BIT_SIZE;
		for($x = 0; $x < Chunk::EDGE_LENGTH; ++$x){
			for($z = 0; $z < Chunk::EDGE_LENGTH; ++$z){
				$currentHeight = $chunk->getHeightMap($x, $z);

				if($currentHeight === World::Y_MAX){
					//this column has a light-filtering block in the top cell - make sure it's lit from above the world
					//light from above the world bounds will not be checked during propagation
					$y = $currentHeight - 1;
					if($this->subChunkExplorer->moveTo($x + $baseX, $y, $z + $baseZ) !== SubChunkExplorerStatus::INVALID){
						$section = $this->subChunkExplorer->currentSubChunk ?? throw new AssumptionFailedError("A subchunk must be selected");
						$filter = $this->lightFilters[$section->getBlockStateId($x, $y & SubChunk::COORD_MASK, $z)] ?? self::BASE_LIGHT_FILTER;
						$this->setAndUpdateLight($x + $baseX, $y, $z + $baseZ, max(0, 15 - $filter));
					}
				}else{
					$maxAdjacentHeight = World::Y_MIN;
					if($x !== 0){
						$maxAdjacentHeight = max($maxAdjacentHeight, $chunk->getHeightMap($x - 1, $z));
					}
					if($x !== 15){
						$maxAdjacentHeight = max($maxAdjacentHeight, $chunk->getHeightMap($x + 1, $z));
					}
					if($z !== 0){
						$maxAdjacentHeight = max($maxAdjacentHeight, $chunk->getHeightMap($x, $z - 1));
					}
					if($z !== 15){
						$maxAdjacentHeight = max($maxAdjacentHeight, $chunk->getHeightMap($x, $z + 1));
					}

					/*
					 * We skip the top two blocks between current height and max adjacent (if there's a difference) because:
					 * - the block next to the highest adjacent will do nothing during propagation (it's surrounded by 15s)
					 * - the block below that block will do the same as the node in the highest adjacent
					 * NOTE: If block opacity becomes direction-aware in the future, the second point will become invalid.
					 */
					$nodeColumnEnd = max($currentHeight, $maxAdjacentHeight - 2);
					for($y = $currentHeight; $y <= $nodeColumnEnd; $y++){
						$this->setAndUpdateLight($x + $baseX, $y, $z + $baseZ, 15);
						$lightSources++;
					}
					for($y = $nodeColumnEnd + 1, $yMax = $lowestClearSubChunk * SubChunk::EDGE_LENGTH; $y < $yMax; $y++){
						if($this->subChunkExplorer->moveTo($x + $baseX, $y, $z + $baseZ) !== SubChunkExplorerStatus::INVALID){
							$this->getCurrentLightArray()->set($x, $y & SubChunk::COORD_MASK, $z, 15);
						}
					}
				}
			}
		}

		return $lightSources;
	}

	private function recalculateHeightMap(Chunk $chunk) : HeightArray{
		$maxSubChunkY = Chunk::MAX_SUBCHUNK_INDEX;
		for(; $maxSubChunkY >= Chunk::MIN_SUBCHUNK_INDEX; $maxSubChunkY--){
			if(!$chunk->getSubChunk($maxSubChunkY)->isEmptyFast()){
				break;
			}
		}
		$result = HeightArray::fill(World::Y_MIN);
		if($maxSubChunkY < Chunk::MIN_SUBCHUNK_INDEX){ //whole column is definitely empty
			return $result;
		}

		for($z = 0; $z < Chunk::EDGE_LENGTH; ++$z){
			for($x = 0; $x < Chunk::EDGE_LENGTH; ++$x){
				$result->set($x, $z, $this->recalculateHeightMapColumn($chunk, $x, $z, $maxSubChunkY));
			}
		}
		return $result;
	}

	private function recalculateHeightMapColumn(Chunk $chunk, int $x, int $z, int $maxSubChunkY) : int{
		for($subChunkY = $maxSubChunkY; $subChunkY >= Chunk::MIN_SUBCHUNK_INDEX; --$subChunkY){
			$layers = $chunk->getSubChunk($subChunkY)->getBlockLayersReadOnly();
			if(!isset($layers[0])){
				continue;
			}
			$base = $layers[0];
			$extra = $layers[1] ?? null;
			for($y = SubChunk::EDGE_LENGTH - 1; $y >= 0; --$y){
				if(isset($this->directSkyLightBlockers[$base->get($x, $y, $z)]) ||
					($extra !== null && isset($this->directSkyLightBlockers[$extra->get($x, $y, $z)]))){
					return $subChunkY * SubChunk::EDGE_LENGTH + $y + 1;
				}
			}
		}

		return World::Y_MIN;
	}
}
