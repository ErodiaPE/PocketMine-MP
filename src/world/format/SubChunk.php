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

namespace pocketmine\world\format;

use function array_map;
use function array_slice;
use function count;

class SubChunk{
	public const COORD_BIT_SIZE = 4;
	public const COORD_MASK = ~(~0 << self::COORD_BIT_SIZE);
	public const EDGE_LENGTH = 1 << self::COORD_BIT_SIZE;

	/** Incremented by every block change, so that users can tell whether blocks changed since they last looked. */
	private int $blockRevision = 0;
	/** The layers can be changed directly after they were given to external code, which leaves the revision as it is. */
	private bool $blockLayersExposed = false;
	/** True only for a biome palette created here and never handed to a caller. */
	private bool $ownsBiomeArray = false;

	private int $stateCheckRevision = -1;
	private int $stateCheckId = -1;
	private bool $stateCheckResult = false;

	private int $collisionCheckRevision = -1;
	private bool $collisionCheckResult = false;

	/**
	 * SubChunk constructor.
	 *
	 * @param PalettedBlockArray[] $blockLayers
	 * @phpstan-param list<PalettedBlockArray> $blockLayers
	 */
	public function __construct(
		private int $emptyBlockId,
		private array $blockLayers,
		private PalettedBlockArray $biomes,
		private ?LightArray $skyLight = null,
		private ?LightArray $blockLight = null
	){
		$this->ownsBiomeArray = false;
	}

	/** @internal */
	public static function createEmptyWithBiome(int $emptyBlockId, int $biomeId) : self{
		$section = new self($emptyBlockId, [], new PalettedBlockArray($biomeId));
		$section->ownsBiomeArray = true;
		return $section;
	}

	/**
	 * Replaces the palettes of fresh sections while preserving the sections themselves.
	 * Returns false without modifying anything if a section may have an existing palette reference.
	 *
	 * @internal
	 * @param SubChunk[] $sections
	 */
	public static function replaceUnsharedBiomeArrays(array $sections, int $originalBiome, PalettedBlockArray $template) : bool{
		foreach($sections as $section){
			if($section::class !== self::class || !$section->ownsBiomeArray || !$section->isEmptyFast() ||
				$section->biomes->getBitsPerBlock() !== 0 || $section->biomes->get(0, 0, 0) !== $originalBiome){
				return false;
			}
		}
		foreach($sections as $section){
			$section->biomes = clone $template;
		}
		return true;
	}

	/**
	 * Returns whether this subchunk contains any non-air blocks.
	 * This function will do a slow check, usually by garbage collecting first.
	 * This is typically useful for disk saving.
	 */
	public function isEmptyAuthoritative() : bool{
		$this->collectGarbage();
		return $this->isEmptyFast();
	}

	/**
	 * Returns a non-authoritative bool to indicate whether the chunk contains any blocks.
	 * This may report non-empty erroneously if the chunk has been modified and not garbage-collected.
	 */
	public function isEmptyFast() : bool{
		return count($this->blockLayers) === 0;
	}

	/**
	 * Returns the block used as the default. This is assumed to refer to air.
	 * If all the blocks in a subchunk layer are equal to this block, the layer is assumed to be empty.
	 */
	public function getEmptyBlockId() : int{ return $this->emptyBlockId; }

	public function getBlockStateId(int $x, int $y, int $z) : int{
		if(count($this->blockLayers) === 0){
			return $this->emptyBlockId;
		}
		return $this->blockLayers[0]->get($x, $y, $z);
	}

	public function setBlockStateId(int $x, int $y, int $z, int $block) : void{
		if(count($this->blockLayers) === 0){
			$this->blockLayers[] = new PalettedBlockArray($this->emptyBlockId);
		}
		$this->blockLayers[0]->set($x, $y, $z, $block);
		++$this->blockRevision;
	}

	public function getExtraBlockStateId(int $x, int $y, int $z) : int{
		return isset($this->blockLayers[1]) ? $this->blockLayers[1]->get($x, $y, $z) : $this->emptyBlockId;
	}

	public function setExtraBlockStateId(int $x, int $y, int $z, int $block) : void{
		if($this->getExtraBlockStateId($x, $y, $z) === $block){
			return;
		}
		while(count($this->blockLayers) < 2){
			$this->blockLayers[] = new PalettedBlockArray($this->emptyBlockId);
		}
		$this->blockLayers[1]->set($x, $y, $z, $block);
		++$this->blockRevision;
	}

	/**
	 * @return PalettedBlockArray[]
	 * @phpstan-return list<PalettedBlockArray>
	 */
	public function getBlockLayers() : array{
		$this->blockLayersExposed = true;
		return $this->blockLayers;
	}

	/**
	 * Same as {@link self::getBlockLayers()}, but the caller promises not to change or keep the layers.
	 * @internal
	 *
	 * @return PalettedBlockArray[]
	 * @phpstan-return list<PalettedBlockArray>
	 */
	public function getBlockLayersReadOnly() : array{
		return static::class === self::class ? $this->blockLayers : $this->getBlockLayers();
	}

	/**
	 * Returns a number which changes with the blocks, or null if changes can't be detected.
	 * @internal
	 */
	public function getBlockRevision() : ?int{
		return $this->blockLayersExposed || static::class !== self::class ? null : $this->blockRevision;
	}

	/**
	 * Returns whether the palette of the first layer contains any of the given states.
	 * @internal
	 *
	 * @param true[] $states
	 * @param int    $statesId different for every different list of states
	 * @phpstan-param array<int, true> $states
	 */
	public function mayContainStates(array $states, int $statesId) : bool{
		if($this->stateCheckRevision === $this->blockRevision && $this->stateCheckId === $statesId && !$this->blockLayersExposed){
			return $this->stateCheckResult;
		}
		$result = false;
		foreach(isset($this->blockLayers[0]) ? $this->blockLayers[0]->getPalette() : [] as $state){
			if(isset($states[$state])){
				$result = true;
				break;
			}
		}
		$this->stateCheckRevision = $this->blockRevision;
		$this->stateCheckId = $statesId;
		return $this->stateCheckResult = $result;
	}

	/**
	 * Returns whether the palette of the first layer contains blocks which are neither empty nor full cubes.
	 * @internal
	 *
	 * @param true[] $partialCollision
	 * @phpstan-param array<int, true> $partialCollision
	 */
	public function hasPartialCollision(array $partialCollision) : bool{
		if($this->collisionCheckRevision !== $this->blockRevision || $this->blockLayersExposed){
			$this->collisionCheckRevision = $this->blockRevision;
			$this->collisionCheckResult = isset($partialCollision[$this->emptyBlockId]);
			foreach(isset($this->blockLayers[0]) ? $this->blockLayers[0]->getPalette() : [] as $state){
				if(isset($partialCollision[$state])){
					$this->collisionCheckResult = true;
					break;
				}
			}
		}
		return $this->collisionCheckResult;
	}

	public function getHighestBlockAt(int $x, int $z) : ?int{
		if(count($this->blockLayers) === 0){
			return null;
		}
		for($y = self::EDGE_LENGTH - 1; $y >= 0; --$y){
			if($this->blockLayers[0]->get($x, $y, $z) !== $this->emptyBlockId){
				return $y;
			}
		}

		return null; //highest block not in this subchunk
	}

	public function getBiomeArray() : PalettedBlockArray{
		$this->ownsBiomeArray = false;
		return $this->biomes;
	}

	public function getBlockSkyLightArray() : LightArray{
		return $this->skyLight ??= LightArray::fill(0);
	}

	public function setBlockSkyLightArray(LightArray $data) : void{
		$this->skyLight = $data;
	}

	public function getBlockLightArray() : LightArray{
		return $this->blockLight ??= LightArray::fill(0);
	}

	public function setBlockLightArray(LightArray $data) : void{
		$this->blockLight = $data;
	}

	/**
	 * @return mixed[]
	 */
	public function __debugInfo() : array{
		return [];
	}

	public function collectGarbage() : void{
		// Only trim trailing empty layers. Removing an empty base would promote the liquid to layer 0.
		$layerCount = 0;
		foreach($this->blockLayers as $index => $layer){
			$layer->collectGarbage();

			if($layer->getBitsPerBlock() !== 0 || $layer->get(0, 0, 0) !== $this->emptyBlockId){
				$layerCount = $index + 1;
			}
		}
		if($layerCount !== count($this->blockLayers)){
			$this->blockLayers = array_slice($this->blockLayers, 0, $layerCount);
			++$this->blockRevision;
		}
		$this->biomes->collectGarbage();

		if($this->skyLight !== null && $this->skyLight->isUniform(0)){
			$this->skyLight = null;
		}
		if($this->blockLight !== null && $this->blockLight->isUniform(0)){
			$this->blockLight = null;
		}
	}

	public function __clone(){
		$this->blockLayers = array_map(function(PalettedBlockArray $array) : PalettedBlockArray{
			return clone $array;
		}, $this->blockLayers);
		$this->blockLayersExposed = false;
		$this->biomes = clone $this->biomes;

		if($this->skyLight !== null){
			$this->skyLight = clone $this->skyLight;
		}
		if($this->blockLight !== null){
			$this->blockLight = clone $this->blockLight;
		}
	}
}
