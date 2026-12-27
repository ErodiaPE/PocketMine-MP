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
use pocketmine\block\utils\CrackableEggTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use function mt_rand;

class TurtleEgg extends Transparent implements Waterloggable{
	use CrackableEggTrait {
		canBePlacedAt as canEggBePlacedAt;
	}

	public const MIN_COUNT = 1;
	public const MAX_COUNT = 4;

	protected int $count = self::MIN_COUNT;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		$w->boundedIntAuto(self::MIN_COUNT, self::MAX_COUNT, $this->count);
		$w->enum($this->crackState);
	}

	public function getCount() : int{ return $this->count; }

	/** @return $this */
	public function setCount(int $count) : self{
		if($count < self::MIN_COUNT || $count > self::MAX_COUNT){
			throw new \InvalidArgumentException("Count must be in range " . self::MIN_COUNT . " ... " . self::MAX_COUNT);
		}
		$this->count = $count;
		return $this;
	}

	protected function recalculateCollisionBoxes() : array{
		return [AxisAlignedBB::one()->contract(3 / 16, 0, 3 / 16)->trim(Facing::UP, 9 / 16)];
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		return ($blockReplace instanceof TurtleEgg && $blockReplace->count < self::MAX_COUNT) ||
			($blockReplace->getSide(Facing::DOWN)->isFullCube() && $this->canEggBePlacedAt($blockReplace, $clickVector, $face, $isClickedBlock));
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		if($blockReplace instanceof TurtleEgg && $blockReplace->count < self::MAX_COUNT){
			$this->count = $blockReplace->count + 1;
			$this->crackState = $blockReplace->crackState;
		}
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	public function onRandomTick() : void{
		if(!$this->getSide(Facing::DOWN)->hasTypeTag(BlockTypeTags::SAND)){
			return;
		}
		$time = $this->position->getWorld()->getTimeOfDay();
		if(($time >= 21600 && $time <= 22550) || mt_rand(1, 500) === 1){
			$this->crack();
		}
	}

	public function onEntityLand(Entity $entity) : ?float{
		if($entity instanceof Living && mt_rand(1, 3) === 1){
			$newState = $this->count > self::MIN_COUNT ? (clone $this)->setCount($this->count - 1) : VanillaBlocks::AIR();
			BlockEventHelper::die($this, $newState);
		}
		return null;
	}

	public function onBreak(Item $item, ?Player $player = null, array &$returnedItems = []) : bool{
		//players take one egg at a time
		if($player !== null && $this->count > self::MIN_COUNT){
			$this->position->getWorld()->setBlock($this->position, (clone $this)->setCount($this->count - 1));
			return true;
		}
		return parent::onBreak($item, $player, $returnedItems);
	}

	public function isAffectedBySilkTouch() : bool{
		return true;
	}

	public function getDropsForCompatibleTool(Item $item) : array{
		return [];
	}
}
