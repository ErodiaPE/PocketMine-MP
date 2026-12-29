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
use pocketmine\block\utils\StaticSupportTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\event\block\StructureGrowEvent;
use pocketmine\item\Fertilizer;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\utils\Random;
use pocketmine\world\generator\object\TreeFactory;
use pocketmine\world\generator\object\TreeType;
use function mt_rand;

/**
 * Either planted on the ground like a sapling, or hanging under mangrove leaves while it matures.
 */
class MangrovePropagule extends Flowable implements FlowingWaterloggable{
	use StaticSupportTrait;

	public const MAX_STAGE = 4;

	protected bool $hanging = false;
	protected int $stage = 0;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->bool($this->hanging);
		$w->boundedIntAuto(0, self::MAX_STAGE, $this->stage);
	}

	public function isHanging() : bool{ return $this->hanging; }

	/** @return $this */
	public function setHanging(bool $hanging) : self{
		$this->hanging = $hanging;
		return $this;
	}

	public function getStage() : int{ return $this->stage; }

	/** @return $this */
	public function setStage(int $stage) : self{
		if($stage < 0 || $stage > self::MAX_STAGE){
			throw new \InvalidArgumentException("Stage must be in range 0 ... " . self::MAX_STAGE);
		}
		$this->stage = $stage;
		return $this;
	}

	private function canBeSupportedAt(Block $block) : bool{
		if($this->hanging){
			return $block->getSide(Facing::UP)->getTypeId() === BlockTypeIds::MANGROVE_LEAVES;
		}
		$supportBlock = $block->getSide(Facing::DOWN);
		return $supportBlock->hasTypeTag(BlockTypeTags::DIRT) ||
			$supportBlock->hasTypeTag(BlockTypeTags::MUD) ||
			$supportBlock->getTypeId() === BlockTypeIds::CLAY ||
			$supportBlock instanceof MossBlock;
	}

	public function onInteract(Item $item, int $face, Vector3 $clickVector, ?Player $player = null, array &$returnedItems = []) : bool{
		if($item instanceof Fertilizer && ($this->hanging ? $this->advance($player) : $this->growTree($player, mt_rand(1, 100) <= 45))){
			$item->applyToPlant($this);

			return true;
		}

		return false;
	}

	public function ticksRandomly() : bool{
		return !$this->hanging || $this->stage < self::MAX_STAGE;
	}

	public function onRandomTick() : void{
		if($this->hanging){
			if($this->stage < self::MAX_STAGE){
				$this->advance(null);
			}
		}elseif($this->position->getWorld()->getFullLight($this->position->up()) >= 9 && mt_rand(1, 7) === 1){
			$this->growTree(null);
		}
	}

	/**
	 * Matures a hanging propagule by one stage.
	 */
	private function advance(?Player $player) : bool{
		return $this->stage < self::MAX_STAGE && BlockEventHelper::grow($this, (clone $this)->setStage($this->stage + 1), $player);
	}

	private function growTree(?Player $player, bool $performGrowth = true) : bool{
		$random = new Random(mt_rand());
		$position = $this->position;
		$transaction = TreeFactory::get($random, TreeType::MANGROVE)->getBlockTransaction($position->getWorld(), $position->getFloorX(), $position->getFloorY(), $position->getFloorZ(), $random);
		if($transaction === null){
			return false;
		}
		if(!$performGrowth){
			return true;
		}

		$ev = new StructureGrowEvent($this, $transaction, $player);
		$ev->call();

		return !$ev->isCancelled() && $transaction->apply();
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return $this->hanging && $this->stage < self::MAX_STAGE ? [] : parent::getDropsForCompatibleTool($item);
	}

	public function getFuelTime() : int{
		return 100;
	}
}
