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
use pocketmine\event\block\StructureGrowEvent;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\utils\Random;
use pocketmine\world\BlockTransaction;
use pocketmine\world\generator\object\HugeMushroom;
use function mt_rand;

class RedMushroom extends Flowable{

	public function ticksRandomly() : bool{
		return true;
	}

	public function onNearbyBlockChange() : void{
		if(!$this->canSurviveAt($this->position)){
			$this->position->getWorld()->useBreakOn($this->position);
		}
	}

	public function onRandomTick() : void{
		if(!$this->canSurviveAt($this->position)){
			$this->position->getWorld()->useBreakOn($this->position);
			return;
		}
		if(mt_rand(1, 25) !== 1){
			return;
		}

		$world = $this->position->getWorld();
		$bx = $this->position->getFloorX();
		$by = $this->position->getFloorY();
		$bz = $this->position->getFloorZ();
		$nearby = 0;
		for($dx = -4; $dx <= 4; ++$dx){
			for($dy = -1; $dy <= 1; ++$dy){
				for($dz = -4; $dz <= 4; ++$dz){
					if($world->getBlockAt($bx + $dx, $by + $dy, $bz + $dz)->hasSameTypeId($this) && ++$nearby >= 5){
						return;
					}
				}
			}
		}

		for($i = 0; $i < 4; ++$i){
			$tx = $bx + mt_rand(-1, 1);
			$ty = $by + mt_rand(-1, 1);
			$tz = $bz + mt_rand(-1, 1);
			if($world->isInWorld($tx, $ty, $tz) && $world->getBlockAt($tx, $ty, $tz)->getTypeId() === BlockTypeIds::AIR && $this->canSurviveAt(new Vector3($tx, $ty, $tz))){
				BlockEventHelper::spread($world->getBlockAt($tx, $ty, $tz), clone $this, $this);
				return;
			}
		}
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer){
			$item->pop();
			if($player === null || !$player->hasFiniteResources() || mt_rand(1, 100) <= 40){
				$this->grow($player);
			}
			return true;
		}
		return false;
	}

	protected function createHugeMushroom() : HugeMushroom{
		return new HugeMushroom(VanillaBlocks::RED_MUSHROOM_BLOCK(), red: true);
	}

	private function grow(?Player $player) : void{
		$random = new Random(mt_rand());
		$transaction = $this->createHugeMushroom()->getBlockTransaction(
			$this->position->getWorld(),
			$this->position->getFloorX(),
			$this->position->getFloorY(),
			$this->position->getFloorZ(),
			$random
		);
		if($transaction === null){
			return;
		}

		$ev = new StructureGrowEvent($this, $transaction, $player);
		$ev->call();
		if(!$ev->isCancelled()){
			$transaction->apply();
		}
	}

	private function canSurviveAt(Vector3 $pos) : bool{
		$world = $this->position->getWorld();
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		if(!$world->isInWorld($x, $y - 1, $z)){
			return false;
		}
		$down = $world->getBlockAt($x, $y - 1, $z);
		if($down->isTransparent()){
			return false;
		}
		$downId = $down->getTypeId();
		return $downId === BlockTypeIds::MYCELIUM ||
			$downId === BlockTypeIds::PODZOL ||
			$down->hasTypeTag(BlockTypeTags::NYLIUM) ||
			$world->getFullLightAt($x, $y, $z) <= 12;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($this->canSurviveAt($this->position)){
			return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
		}

		return false;
	}
}
