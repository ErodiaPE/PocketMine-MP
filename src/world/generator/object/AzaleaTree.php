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
use pocketmine\block\utils\DirtType;
use pocketmine\block\VanillaBlocks;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\ChunkManager;
use pocketmine\world\World;

final class AzaleaTree extends Tree{
	/** @var Vector3[] */
	private array $foliageAttachments = [];

	public function __construct(){
		parent::__construct(VanillaBlocks::OAK_LOG(), VanillaBlocks::AZALEA_LEAVES(), 5);
	}

	public function getBlockTransaction(ChunkManager $world, int $x, int $y, int $z, Random $random) : ?BlockTransaction{
		$this->treeHeight = 4 + $random->nextBoundedInt(2);
		$this->foliageAttachments = [];
		return parent::getBlockTransaction($world, $x, $y, $z, $random);
	}

	protected function generateTrunkHeight(Random $random) : int{
		return $this->treeHeight;
	}

	protected function canGrowOn(Block $block) : bool{
		return parent::canGrowOn($block) || $block->getTypeId() === BlockTypeIds::CLAY;
	}

	protected function getClearanceRadius(int $height) : int{
		return $height === 0 ? 0 : 1;
	}

	protected function placeTrunk(int $x, int $y, int $z, Random $random, int $trunkHeight, BlockTransaction $transaction) : void{
		$transaction->addBlockAt($x, $y - 1, $z, VanillaBlocks::DIRT()->setDirtType(DirtType::ROOTED));

		[$dx, , $dz] = Facing::OFFSET[Facing::HORIZONTAL[$random->nextBoundedInt(4)]];
		for($height = 0; $height < $trunkHeight - 1; ++$height){
			$this->addLog($transaction, $x, $y + $height, $z, $this->trunkBlock);
			if($height >= 2){
				$this->foliageAttachments[] = new Vector3($x, $y + $height, $z);
			}
		}
		for($step = 1; $step <= 2; ++$step){
			$xx = $x + $dx * $step;
			$yy = $y + $trunkHeight - 1;
			$zz = $z + $dz * $step;
			$this->addLog($transaction, $xx, $yy, $zz, $this->trunkBlock);
			$this->foliageAttachments[] = new Vector3($xx, $yy, $zz);
		}
	}

	protected function placeCanopy(int $x, int $y, int $z, Random $random, BlockTransaction $transaction) : void{
		$radius = 3;
		$foliageHeight = 2;
		$attempts = 33;

		$visited = [];
		foreach($this->foliageAttachments as $attachment){
			$centerX = $attachment->getFloorX();
			$centerY = $attachment->getFloorY();
			$centerZ = $attachment->getFloorZ();

			for($a = 0; $a < $attempts; ++$a){
				$dx = $random->nextBoundedInt($radius) - $random->nextBoundedInt($radius);
				$dy = $random->nextBoundedInt($foliageHeight) - $random->nextBoundedInt($foliageHeight);
				$dz = $random->nextBoundedInt($radius) - $random->nextBoundedInt($radius);

				$xx = $centerX + $dx;
				$yy = $centerY + $dy;
				$zz = $centerZ + $dz;

				$hash = World::blockHash($xx, $yy, $zz);
				if(isset($visited[$hash])){
					continue;
				}
				$visited[$hash] = true;

				$existing = $transaction->fetchBlockAt($xx, $yy, $zz);
				if($this->canOverride($existing)){
					$leafBlock = ($random->nextBoundedInt(4) === 0) ? VanillaBlocks::FLOWERING_AZALEA_LEAVES() : VanillaBlocks::AZALEA_LEAVES();
					$transaction->addBlockAt($xx, $yy, $zz, $leafBlock);
				}
			}
		}
	}

	protected function canOverride(Block $block) : bool{
		return parent::canOverride($block)
			|| $block->getTypeId() === BlockTypeIds::AZALEA
			|| $block->getTypeId() === BlockTypeIds::FLOWERING_AZALEA;
	}
}
