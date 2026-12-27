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

namespace pocketmine\item;

use pocketmine\block\Block;
use pocketmine\block\BubbleColumn;
use pocketmine\block\Liquid;
use pocketmine\block\Water;
use pocketmine\entity\Boat as BoatEntity;
use pocketmine\entity\ChestBoat;
use pocketmine\entity\Location;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function floor;
use function is_finite;
use function max;
use function min;

class Boat extends Item{
	private const MAX_PLACE_DISTANCE = 5.0;
	private const EPSILON = 0.00001;

	private BoatType $boatType;

	public function __construct(ItemIdentifier $identifier, string $name, BoatType $boatType, private bool $hasChest = false){
		parent::__construct($identifier, $name);
		$this->boatType = $boatType;
	}

	public function getType() : BoatType{
		return $this->boatType;
	}

	public function hasChest() : bool{
		return $this->hasChest;
	}

	public function getFuelTime() : int{
		return 1200; //400 in PC
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		$target = $blockClicked->getPosition()->addVector($clickVector);
		$eye = $player->getEyePos();
		$direction = $target->subtractVector($eye);
		if(!is_finite($direction->lengthSquared()) || !$player->canInteract($target, self::MAX_PLACE_DISTANCE)){
			return ItemUseResult::FAIL;
		}

		// Continue the ray slightly beyond the packet's surface coordinates to accommodate rounding.
		$end = $target->addVector($direction->normalize()->multiply(self::EPSILON));
		return $this->place($player, $eye, $end, $blockClicked);
	}

	public function onClickAir(Player $player, Vector3 $directionVector, array &$returnedItems) : ItemUseResult{
		if(!is_finite($directionVector->lengthSquared())){
			return ItemUseResult::FAIL;
		}

		$eye = $player->getEyePos();
		return $this->place($player, $eye, $eye->addVector($directionVector->normalize()->multiply(self::MAX_PLACE_DISTANCE)));
	}

	/** @return array{Block, RayTraceResult}|null */
	private static function findPlacementHit(World $world, Vector3 $eye, Vector3 $end) : ?array{
		$rayBounds = new AxisAlignedBB(
			min($eye->x, $end->x), min($eye->y, $end->y), min($eye->z, $end->z),
			max($eye->x, $end->x), max($eye->y, $end->y), max($eye->z, $end->z)
		);
		$rayBounds->expand(self::EPSILON, self::EPSILON, self::EPSILON);
		$closest = null;
		$closestDistance = $eye->distanceSquared($end);
		foreach($world->getCollisionBlocks($rayBounds) as $block){
			$hit = $block->calculateIntercept($eye, $end);
			if($hit !== null && ($distance = $eye->distanceSquared($hit->hitVector)) <= $closestDistance){
				$closest = [$block, $hit];
				$closestDistance = $distance;
			}
		}
		if($closestDistance <= 0.0){
			return null;
		}

		// Liquids have no collision boxes. Check their volumes up to the nearest solid hit.
		foreach(VoxelRayTrace::betweenPoints($eye, $closest[1]->hitVector ?? $end) as $voxel){
			$x = $voxel->getFloorX();
			$y = $voxel->getFloorY();
			$z = $voxel->getFloorZ();
			if(!self::isPlacementChunkAvailable($world, $x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE)){
				return null;
			}
			$block = $world->getBlockAt($x, $y, $z);
			if($block instanceof Liquid || $block instanceof BubbleColumn){
				$surface = $block instanceof Water ? BoatEntity::getWaterSurface($block) : $y + 1;
				$volume = new AxisAlignedBB($x, $y, $z, $x + 1, $surface, $z + 1);
				if($volume->isVectorInside($eye)){
					return null;
				}
				$hit = $volume->calculateIntercept($eye, $end);
				if($hit !== null && $eye->distanceSquared($hit->hitVector) < $closestDistance){
					return [$block, $hit];
				}
			}
		}

		return $closest;
	}

	private static function isPlacementChunkAvailable(World $world, int $chunkX, int $chunkZ) : bool{
		return $world->isChunkLoaded($chunkX, $chunkZ) && !$world->isChunkLocked($chunkX, $chunkZ);
	}

	private function place(Player $player, Vector3 $eye, Vector3 $end, ?Block $expectedBlock = null) : ItemUseResult{
		$world = $player->getWorld();
		if($this->isNull() || !$world->isLoaded() || $eye->equals($end) ||
			($player->hasFiniteResources() && !$player->getInteractionHand()->getInventory($player)->getItemInHand()->equalsExact($this))){
			return ItemUseResult::FAIL;
		}

		$target = self::findPlacementHit($world, $eye, $end);
		if($target === null){
			return ItemUseResult::FAIL;
		}

		[$block, $hit] = $target;
		if($expectedBlock !== null && !$block->getPosition()->equals($expectedBlock->getPosition())){
			return ItemUseResult::FAIL;
		}
		if(!$block instanceof Water && !$block instanceof BubbleColumn && (!$block->isSolid() || $hit->hitFace !== Facing::UP)){
			return ItemUseResult::FAIL;
		}

		$x = $hit->hitVector->x;
		$y = $hit->bb->maxY;
		$z = $hit->hitVector->z;
		$radius = BoatEntity::WIDTH / 2;
		$bounds = new AxisAlignedBB($x - $radius, $y + self::EPSILON, $z - $radius, $x + $radius, $y + BoatEntity::HEIGHT, $z + $radius);
		$minX = (int) floor($bounds->minX);
		$minY = (int) floor($y);
		$minZ = (int) floor($bounds->minZ);
		$maxX = (int) floor($bounds->maxX);
		$maxY = (int) floor($bounds->maxY);
		$maxZ = (int) floor($bounds->maxZ);
		if(!$world->isInWorld($minX, $minY, $minZ) || !$world->isInWorld($maxX, $maxY, $maxZ)){
			return ItemUseResult::FAIL;
		}
		for($chunkX = $minX >> Chunk::COORD_BIT_SIZE; $chunkX <= ($maxX >> Chunk::COORD_BIT_SIZE); ++$chunkX){
			for($chunkZ = $minZ >> Chunk::COORD_BIT_SIZE; $chunkZ <= ($maxZ >> Chunk::COORD_BIT_SIZE); ++$chunkZ){
				if(!self::isPlacementChunkAvailable($world, $chunkX, $chunkZ)){
					return ItemUseResult::FAIL;
				}
			}
		}
		if($world->getCollisionBlocks($bounds, true) !== [] || $world->getNearbyEntities($bounds) !== []){
			return ItemUseResult::FAIL;
		}

		$location = new Location($x, $y, $z, $world, $player->getLocation()->yaw + 90, 0);
		$boat = $this->hasChest ? new ChestBoat($location, null, $this->boatType) : new BoatEntity($location, null, $this->boatType);
		if($this->hasCustomName()){
			$boat->setNameTag($this->getCustomName());
		}
		$boat->spawnToAll();
		$this->pop();
		return ItemUseResult::SUCCESS;
	}
}
