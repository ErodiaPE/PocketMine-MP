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

use pocketmine\block\tile\PistonArm as TilePistonArm;
use pocketmine\block\utils\AnyFacing;
use pocketmine\block\utils\AnyFacingTrait;
use pocketmine\block\utils\FacingTowardsPlayerTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use pocketmine\world\format\Chunk;
use pocketmine\world\World;
use function count;
use function in_array;

class Piston extends Transparent implements AnyFacing, Waterloggable{
	use AnyFacingTrait;
	use FacingTowardsPlayerTrait;

	private const UPDATE_DELAY = 2;
	private const MAX_MOVED_BLOCKS = 12;

	public function isSticky() : bool{
		return false;
	}

	public function onNearbyBlockChange() : void{
		$this->onRedstoneUpdate(RedstonePower::getInput($this, $this->facing));
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($player !== null){
			$this->facing = $this->getFacingTowardsPlayer($blockReplace, $player);
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function writeStateToWorld() : void{
		parent::writeStateToWorld();
		$tile = $this->position->getWorld()->getTile($this->position);
		if($tile instanceof TilePistonArm){
			$tile->setSticky($this->isSticky());
		}
	}

	/**
	 * Receives the aggregate input level from the redstone engine.
	 */
	public function onRedstoneUpdate(int $power) : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		if(!$tile instanceof TilePistonArm){
			return;
		}

		$head = $this->getHeadPosition();
		$powered = $power > 0;
		if(!self::isLoaded($world, $head) || $powered === $this->isOwnHead($world->getBlock($head))){
			$tile->setPendingExtension(null);
			return;
		}
		$tile->setPendingExtension($powered);
		$world->scheduleDelayedBlockUpdate($this->position, self::UPDATE_DELAY);
	}

	public function onScheduledUpdate() : void{
		$world = $this->position->getWorld();
		$tile = $world->getTile($this->position);
		$head = $this->getHeadPosition();
		if(!$tile instanceof TilePistonArm || ($extend = $tile->takePendingExtension()) === null || !self::isLoaded($world, $head)){
			return;
		}

		$headBlock = $world->getBlock($head);
		if($extend === $this->isOwnHead($headBlock) || $world->getTile($head) !== null){
			return;
		}

		$blocks = [];
		$direction = $extend ? $this->facing : Facing::opposite($this->facing);
		$space = $extend ? $this->position : $head;
		if($extend || $this->isSticky()){
			$start = $extend ? $head : $head->getSide($this->facing);
			if(!$this->collectMovement($start, $direction, $space, $blocks)){
				if($extend){
					return;
				}
				// A blocked sticky pull still retracts the head.
				$blocks = [];
			}
		}

		$transaction = new BlockTransaction($world);
		$transaction->addValidator(static fn(ChunkManager $_, int $x, int $y, int $z) : bool =>
			$world->isChunkLoaded($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE) && $world->getTileAt($x, $y, $z) === null
		);

		$transaction->addBlock($head, $extend ?
			($this->isSticky() ? VanillaBlocks::STICKY_PISTON_ARM_COLLISION() : VanillaBlocks::PISTON_ARM_COLLISION())->setFacing($this->facing) :
			VanillaBlocks::AIR()
		);
		if($extend && self::isOccupiedByEntity($world, $head)){
			return;
		}

		foreach($blocks as $block){
			if(!$block->getPosition()->equals($head)){
				$transaction->addBlock($block->getPosition(), VanillaBlocks::AIR());
			}
		}
		foreach($blocks as $block){
			$transaction->addBlock($block->getPosition()->getSide($direction), $block);
		}
		if($transaction->apply()){
			$tile->setExtended($extend);
		}
	}

	private function getHeadPosition() : Vector3{
		return $this->position->getSide($this->facing);
	}

	private function isOwnHead(Block $block) : bool{
		return $block instanceof PistonArmCollision && $block->isSticky() === $this->isSticky() && $block->getFacing() === $this->facing;
	}

	private static function isLoaded(World $world, Vector3 $position) : bool{
		return $world->isInWorld($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()) && $world->isInLoadedTerrain($position);
	}

	private static function isOccupiedByEntity(World $world, Vector3 $position) : bool{
		return $world->getNearbyEntities(AxisAlignedBB::one()->offset($position->x, $position->y, $position->z)) !== [];
	}

	private static function isMovable(Block $block) : bool{
		// Moving a tile or a multi-block structure requires moving more than one runtime state.
		return $block->getIdInfo()->getTileClass() === null &&
			$block->getBreakInfo()->isBreakable() &&
			($block->isFullCube() || $block instanceof HoneyBlock) &&
			!in_array($block->getTypeId(), [
				BlockTypeIds::OBSIDIAN, BlockTypeIds::CRYING_OBSIDIAN, BlockTypeIds::GLOWING_OBSIDIAN,
				BlockTypeIds::REINFORCED_DEEPSLATE, BlockTypeIds::RESPAWN_ANCHOR, BlockTypeIds::BUDDING_AMETHYST,
				BlockTypeIds::ALLOW, BlockTypeIds::DENY, BlockTypeIds::BORDER_BLOCK
			], true);
	}

	/** @param array<int, Block> $blocks */
	private function collectMovement(Vector3 $position, int $direction, Vector3 $space, array &$blocks) : bool{
		$world = $this->position->getWorld();
		if($position->equals($space)){
			return !$position->equals($this->position);
		}
		if(!self::isLoaded($world, $position) || $world->getTile($position) !== null){
			return false;
		}

		$hash = World::blockHash($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		$block = $world->getBlock($position);
		if(isset($blocks[$hash]) || $block instanceof Air){
			return true;
		}
		if(count($blocks) >= self::MAX_MOVED_BLOCKS || !self::isMovable($block)){
			return false;
		}

		$blocks[$hash] = $block;
		$destination = $position->getSide($direction);
		if(!$this->collectMovement($destination, $direction, $space, $blocks) || self::isOccupiedByEntity($world, $destination)){
			return false;
		}

		if($block instanceof Slime || $block instanceof HoneyBlock){
			foreach(Facing::ALL as $face){
				if($face === $direction){
					continue;
				}
				$adjacent = $position->getSide($face);
				if($adjacent->equals($this->position) || $adjacent->equals($space) ||
					!$world->isInWorld($adjacent->getFloorX(), $adjacent->getFloorY(), $adjacent->getFloorZ())){
					continue;
				}
				if(!$world->isInLoadedTerrain($adjacent)){
					return false;
				}
				$neighbour = $world->getBlock($adjacent);
				if(self::isMovable($neighbour) && $world->getTile($adjacent) === null &&
					!($block instanceof Slime && $neighbour instanceof HoneyBlock) &&
					!($block instanceof HoneyBlock && $neighbour instanceof Slime) &&
					!$this->collectMovement($adjacent, $direction, $space, $blocks)){
					return false;
				}
			}
		}
		return true;
	}

	public function getAffectedBlocks() : array{
		$arm = $this->getSide($this->facing);
		if($this->isOwnHead($arm)){
			return [$this, $arm];
		}
		return parent::getAffectedBlocks();
	}
}
