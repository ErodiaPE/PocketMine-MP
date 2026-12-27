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

namespace pocketmine\block;

use pocketmine\block\utils\BlockEventHelper;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\format\Chunk;
use pocketmine\world\format\SubChunk;
use function array_intersect_key;
use function max;
use function min;
use function mt_rand;

class Vine extends Flowable implements Waterloggable{

	/** @var int[] */
	protected array $faces = [];

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->horizontalFacingFlags($this->faces);
	}

	/** @return int[] */
	public function getFaces() : array{ return $this->faces; }

	public function hasFace(int $face) : bool{
		return isset($this->faces[$face]);
	}

	/**
	 * @param int[] $faces
	 * @phpstan-param list<Facing::NORTH|Facing::EAST|Facing::SOUTH|Facing::WEST> $faces
	 * @return $this
	 */
	public function setFaces(array $faces) : self{
		$uniqueFaces = [];
		foreach($faces as $face){
			if($face !== Facing::NORTH && $face !== Facing::SOUTH && $face !== Facing::WEST && $face !== Facing::EAST){
				throw new \InvalidArgumentException("Facing can only be north, east, south or west");
			}
			$uniqueFaces[$face] = $face;
		}
		$this->faces = $uniqueFaces;
		return $this;
	}

	/** @return $this */
	public function setFace(int $face, bool $value) : self{
		if($face !== Facing::NORTH && $face !== Facing::SOUTH && $face !== Facing::WEST && $face !== Facing::EAST){
			throw new \InvalidArgumentException("Facing can only be north, east, south or west");
		}
		if($value){
			$this->faces[$face] = $face;
		}else{
			unset($this->faces[$face]);
		}
		return $this;
	}

	public function hasEntityCollision() : bool{
		return true;
	}

	public function canClimb() : bool{
		return true;
	}

	public function canBeReplaced() : bool{
		return true;
	}

	public function onEntityInside(Entity $entity) : bool{
		$entity->resetFallDistance();
		return true;
	}

	protected function recalculateCollisionBoxes() : array{
		return [];
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$supportFace = Facing::opposite($face);
		if($supportFace === Facing::DOWN || !$blockReplace->getSide($supportFace)->isFullCube()){
			return false;
		}

		$this->faces = $blockReplace instanceof Vine ? $blockReplace->faces : [];
		if($supportFace !== Facing::UP){
			if($this->hasFace($supportFace)){
				return false;
			}
			$this->faces[$supportFace] = $supportFace;
		}elseif($blockReplace instanceof Vine){
			return false; // The ceiling face is implicit in Bedrock.
		}

		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onNearbyBlockChange() : void{
		$changed = false;

		$up = $this->getSide(Facing::UP);
		//check which faces have corresponding vines in the block above
		$supportedFaces = $up instanceof Vine ? array_intersect_key($this->faces, $up->faces) : [];

		$world = $this->position->getWorld();
		foreach($this->faces as $face){
			if(isset($supportedFaces[$face])){
				continue;
			}
			$support = $this->getSide($face);
			// Older worlds allow solid partial supports. Unloaded neighbours look like air.
			if(!$support->isSolid() && (!$support instanceof Air || $world->isInLoadedTerrain($support->getPosition()))){
				unset($this->faces[$face]);
				$changed = true;
			}
		}

		if($this->faces === [] && !$up->isFullCube()){
			$world->useBreakOn($this->position);
		}elseif($changed){
			$world->setBlock($this->position, $this);
		}
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function onRandomTick() : void{
		if(mt_rand(0, 3) !== 0){
			return;
		}

		$direction = Facing::ALL[mt_rand(0, 5)];
		$target = $this->getSide($direction);
		if(!$this->canSpreadTo($target)){
			return;
		}
		if($direction === Facing::DOWN){
			if($target instanceof Air || $target instanceof self){
				$this->spreadVertically($target, false);
			}
		}elseif($direction === Facing::UP){
			if($target instanceof Air && !$this->isGrowthAreaCrowded()){
				$this->spreadVertically($target, true);
			}
		}elseif(!$this->hasFace($direction) && !$this->isGrowthAreaCrowded()){
			$this->spreadHorizontally($target, $direction);
		}
	}

	private function canSpreadTo(Block $target) : bool{
		$pos = $target->getPosition();
		$world = $this->position->getWorld();
		return $world->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()) && $world->isInLoadedTerrain($pos);
	}

	private function isGrowthAreaCrowded() : bool{
		$world = $this->position->getWorld();
		$originX = $this->position->getFloorX();
		$originY = $this->position->getFloorY();
		$originZ = $this->position->getFloorZ();
		$count = 0;
		$type = $this->getTypeId();
		$minY = max($originY - 1, $world->getMinY());
		$maxY = min($originY + 1, $world->getMaxY() - 1);
		// Split each row at the chunk boundary instead of looking up the world for all 243 cells.
		for($x = $originX - 4; $x <= $originX + 4; ++$x){
			for($cz = ($originZ - 4) >> Chunk::COORD_BIT_SIZE; $cz <= (($originZ + 4) >> Chunk::COORD_BIT_SIZE); ++$cz){
				$chunk = $world->getChunk($x >> Chunk::COORD_BIT_SIZE, $cz);
				if($chunk === null){
					continue;
				}
				$baseZ = $cz << Chunk::COORD_BIT_SIZE;
				$minZ = max(0, $originZ - 4 - $baseZ);
				$maxZ = min(Chunk::COORD_MASK, $originZ + 4 - $baseZ);
				for($y = $minY; $y <= $maxY; ++$y){
					$layer = $chunk->getSubChunk($y >> SubChunk::COORD_BIT_SIZE)->getBlockLayersReadOnly()[0] ?? null;
					if($layer === null){
						continue;
					}
					for($z = $minZ; $z <= $maxZ; ++$z){
						if(($layer->get($x & Chunk::COORD_MASK, $y & SubChunk::COORD_MASK, $z) >> self::INTERNAL_STATE_DATA_BITS) === $type && ++$count >= 5){
							return true;
						}
					}
				}
			}
		}
		return false;
	}

	private function spreadVertically(Air|Vine $target, bool $upwards) : void{
		$newVine = $target instanceof self ? clone $target : (clone $this)->setFaces([]);
		$changed = false;
		foreach($this->faces as $face){
			if(!$newVine->hasFace($face) && mt_rand(0, 1) === 0 && (!$upwards || $target->getSide($face)->isFullCube())){
				$newVine->setFace($face, true);
				$changed = true;
			}
		}
		if($changed){
			BlockEventHelper::spread($target, $newVine, $this);
		}
	}

	private function spreadHorizontally(Block $target, int $direction) : void{
		if(!$target instanceof Air){
			if($target->isFullCube()){
				BlockEventHelper::spread($this, (clone $this)->setFace($direction, true), $this);
			}
			return;
		}

		$wrapTarget = null;
		foreach([Facing::rotateY($direction, false), Facing::rotateY($direction, true)] as $face){
			if(!$this->hasFace($face)){
				continue;
			}
			$corner = $target->getSide($face);
			if($corner->isFullCube()){
				BlockEventHelper::spread($target, (clone $this)->setFaces([])->setFace($face, true), $this);
				return;
			}
			if($wrapTarget === null && $corner instanceof Air && $this->canSpreadTo($corner) && $this->getSide($face)->isFullCube()){
				$wrapTarget = $corner;
			}
		}

		if($wrapTarget !== null){
			BlockEventHelper::spread($wrapTarget, (clone $this)->setFaces([])->setFace(Facing::opposite($direction), true), $this);
		}elseif($target->getSide(Facing::UP)->isFullCube()){
			BlockEventHelper::spread($target, (clone $this)->setFaces([]), $this);
		}
	}

	public function getDrops(Item $item) : array{
		if(($item->getBlockToolType() & BlockToolType::SHEARS) !== 0){
			return $this->getDropsForCompatibleTool($item);
		}

		return [];
	}

	public function getFlameEncouragement() : int{
		return 15;
	}

	public function getFlammability() : int{
		return 100;
	}
}
