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

namespace pocketmine\block\utils;

use pocketmine\block\Block;
use pocketmine\block\Water;
use pocketmine\math\Vector3;

/**
 * Eggs which crack over time.
 * shortcut: they stay at the last stage, as there are no mobs to hatch and removing them would just destroy them.
 */
trait CrackableEggTrait{
	protected EggCrackState $crackState = EggCrackState::NO_CRACKS;

	public function getCrackState() : EggCrackState{ return $this->crackState; }

	/** @return $this */
	public function setCrackState(EggCrackState $crackState) : self{
		$this->crackState = $crackState;
		return $this;
	}

	private function crack() : void{
		$next = $this->crackState->next();
		if($next !== null){
			BlockEventHelper::grow($this, (clone $this)->setCrackState($next), null);
		}
	}

	public function canBePlacedAt(Block $blockReplace, Vector3 $clickVector, int $face, bool $isClickedBlock) : bool{
		//eggs can't be waterlogged, so don't let them destroy water sources
		return !($blockReplace instanceof Water && $blockReplace->isSource()) &&
			parent::canBePlacedAt($blockReplace, $clickVector, $face, $isClickedBlock);
	}

	public function ticksRandomly() : bool{
		return true;
	}

	public function isSolid() : bool{
		return false;
	}

	public function getSupportType(int $facing) : SupportType{
		return SupportType::NONE;
	}
}
