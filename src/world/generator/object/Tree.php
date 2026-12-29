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

namespace pocketmine\world\generator\object;

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BlockTypeTags;
use pocketmine\block\Leaves;
use pocketmine\block\Liquid;
use pocketmine\block\MangrovePropagule;
use pocketmine\block\MossBlock;
use pocketmine\block\Sapling;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use function abs;
use function max;

abstract class Tree{
	/** Side of the square trunk; (x, z) is its north-west column */
	protected int $trunkWidth = 1;
	/** Giant jungle and spruce trunks end in a single north-west log. */
	protected bool $taperedTrunk = false;
	private bool $obstructed = false;
	/** @var array<int, array<int, array<int, true>>> */
	private array $placedLogs = [];

	public function __construct(
		protected Block $trunkBlock,
		protected Block $leafBlock,
		protected int $treeHeight = 7,
		private readonly bool $trunkVines = false
	){}

	public function canPlaceObject(ChunkManager $world, int $x, int $y, int $z, Random $random) : bool{
		if(!$world->isInWorld($x, $y - 1, $z)){
			return false;
		}
		for($xx = 0; $xx < $this->trunkWidth; ++$xx){
			for($zz = 0; $zz < $this->trunkWidth; ++$zz){
				if(!$this->canGrowOn($world->getBlockAt($x + $xx, $y - 1, $z + $zz))){
					return false;
				}
			}
		}
		for($yy = 0; $yy <= $this->treeHeight; ++$yy){
			$radiusToCheck = $this->getClearanceRadius($yy);
			for($xx = -$radiusToCheck; $xx < ($radiusToCheck + $this->trunkWidth); ++$xx){
				for($zz = -$radiusToCheck; $zz < ($radiusToCheck + $this->trunkWidth); ++$zz){
					if(!$this->canOverride($world->getBlockAt($x + $xx, $y + $yy, $z + $zz))){
						return false;
					}
				}
			}
		}

		return true;
	}

	protected function canGrowOn(Block $block) : bool{
		return $block->hasTypeTag(BlockTypeTags::DIRT) ||
			$block->hasTypeTag(BlockTypeTags::MUD) ||
			$block instanceof MossBlock;
	}

	protected function getClearanceRadius(int $height) : int{
		return match(true){
			$height === 0 => 0,
			$height >= $this->treeHeight - 2 => 2,
			default => 1,
		};
	}

	/**
	 * Returns the BlockTransaction containing all the blocks the tree would change upon growing at the given coordinates
	 * or null if the tree can't be grown
	 */
	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		if(!$this->canPlaceObject($world, $x, $y, $z, $random)){
			return null;
		}

		$transaction = new BlockTransaction($world);
		$this->obstructed = false;
		$this->placedLogs = [];
		$trunkHeight = $this->generateTrunkHeight($random);
		$this->placeTrunk($x, $y, $z, $random, $trunkHeight, $transaction);
		$this->placeCanopy($x, $y, $z, $random, $transaction);
		if($this->trunkVines){
			$this->placeTrunkVines($transaction, $x, $y, $z, $trunkHeight, $random, 2);
		}
		$this->placedLogs = [];

		foreach($transaction->getBlocks() as [$xx, $yy, $zz, $_]){
			if(!$world->isInWorld($xx, $yy, $zz)){
				return null;
			}
		}

		return $this->obstructed ? null : $transaction;
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight - 1;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		for($xx = $x; $xx < $x + $this->trunkWidth; ++$xx){
			for($zz = $z; $zz < $z + $this->trunkWidth; ++$zz){
				// The base dirt block
				$transaction->addBlockAt($xx, $y - 1, $zz, VanillaBlocks::DIRT());

				$height = $this->taperedTrunk && ($xx !== $x || $zz !== $z) ? $trunkHeight - 1 : $trunkHeight;
				for($yy = 0; $yy < $height; ++$yy){
					$this->addLog($transaction, $xx, $y + $yy, $zz, $this->trunkBlock);
				}
			}
		}
	}

	/**
	 * Places a log or marks the tree obstructed. Branches may overlap logs placed by this tree.
	 */
	protected function addLog(BlockTransaction $transaction, int $x, int $y, int $z, Block $log) : void{
		$existing = $transaction->fetchBlockAt($x, $y, $z);
		if($this->canOverride($existing)){
			$transaction->addBlockAt($x, $y, $z, $log);
			$this->placedLogs[$x][$y][$z] = true;
		}elseif(!isset($this->placedLogs[$x][$y][$z])){
			$this->obstructed = true;
		}
	}

	protected function addLeaf(BlockTransaction $transaction, int $x, int $y, int $z) : void{
		if($this->canOverride($transaction->fetchBlockAt($x, $y, $z))){
			$transaction->addBlockAt($x, $y, $z, $this->leafBlock);
		}
	}

	/**
	 * Places a rounded horizontal layer of leaves around a square of the given width, without replacing obstacles.
	 */
	protected function placeLeafDisc(BlockTransaction $transaction, int $x, int $y, int $z, int $radius, int $width = 1, bool $strict = false) : void{
		$limit = $radius * $radius + ($strict ? 0 : $radius);
		for($dx = -$radius; $dx < $width + $radius; ++$dx){
			$xOff = max(-$dx, 0, $dx - $width + 1);
			for($dz = -$radius; $dz < $width + $radius; ++$dz){
				$zOff = max(-$dz, 0, $dz - $width + 1);
				if($xOff * $xOff + $zOff * $zOff <= $limit){
					$this->addLeaf($transaction, $x + $dx, $y, $z + $dz);
				}
			}
		}
	}

	protected function placeTrunkVines(BlockTransaction $transaction, int $x, int $y, int $z, int $height, Random $random, int $chanceDenominator) : void{
		for($yy = 1; $yy < $height; ++$yy){
			for($xx = 0; $xx < $this->trunkWidth; ++$xx){
				for($zz = 0; $zz < $this->trunkWidth; ++$zz){
					if($transaction->fetchBlockAt($x + $xx, $y + $yy, $z + $zz)->getTypeId() !== $this->trunkBlock->getTypeId()){
						continue;
					}
					foreach(Facing::HORIZONTAL as $facing){
						[$dx, , $dz] = Facing::OFFSET[$facing];
						$vx = $x + $xx + $dx;
						$vz = $z + $zz + $dz;
						if($transaction->fetchBlockAt($vx, $y + $yy, $vz)->getTypeId() === BlockTypeIds::AIR && $random->nextBoundedInt($chanceDenominator) === 0){
							$transaction->addBlockAt($vx, $y + $yy, $vz, VanillaBlocks::VINES()->setFace(Facing::opposite($facing), true));
						}
					}
				}
			}
		}
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		for($yy = $y - 3 + $this->treeHeight; $yy <= $y + $this->treeHeight; ++$yy){
			$yOff = $yy - ($y + $this->treeHeight);
			$mid = (int) (1 - $yOff / 2);
			for($xx = $x - $mid; $xx <= $x + $mid; ++$xx){
				$xOff = abs($xx - $x);
				for($zz = $z - $mid; $zz <= $z + $mid; ++$zz){
					$zOff = abs($zz - $z);
					if($xOff === $mid && $zOff === $mid && ($yOff === 0 || $random->nextBoundedInt(2) === 0)){
						continue;
					}
					if($this->canOverride($transaction->fetchBlockAt($xx, $yy, $zz))){
						$transaction->addBlockAt($xx, $yy, $zz, $this->leafBlock);
					}
				}
			}
		}
	}

	protected function canOverride(Block $block) : bool{
		return (!$block instanceof Liquid && $block->canBeReplaced()) ||
			$block instanceof Sapling || $block instanceof MangrovePropagule || $block instanceof Leaves;
	}
}
