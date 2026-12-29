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

namespace pocketmine\block\tile;

use pocketmine\block\DriedGhast as DriedGhastBlock;
use pocketmine\nbt\tag\CompoundTag;
use function max;
use function min;

final class DriedGhast extends Tile{
	private const TAG_HYDRATING = "PMMP_Hydrating";
	private const TAG_REMAINING_TICKS = "PMMP_HydrationTicks";

	private ?bool $hydrating = null;
	private int $remainingTicks = 0;
	private ?int $stageEnd = null;

	public function readSaveData(CompoundTag $nbt) : void{
		$this->stopTimer();
		if($nbt->getTag(self::TAG_REMAINING_TICKS) !== null){
			$this->hydrating = $nbt->getByte(self::TAG_HYDRATING, 0) !== 0;
			$this->remainingTicks = max(0, min(DriedGhastBlock::REHYDRATION_STAGE_TICKS, $nbt->getInt(self::TAG_REMAINING_TICKS)));
		}
	}

	protected function writeSaveData(CompoundTag $nbt) : void{
		if($this->hydrating !== null){
			$nbt->setByte(self::TAG_HYDRATING, $this->hydrating ? 1 : 0);
			$nbt->setInt(self::TAG_REMAINING_TICKS, $this->getRemainingTicks());
		}
	}

	public function isHydrating() : ?bool{
		return $this->hydrating;
	}

	public function getRemainingTicks() : int{
		return $this->stageEnd !== null ? max(0, $this->stageEnd - $this->position->getWorld()->getServer()->getTick()) : $this->remainingTicks;
	}

	/** Returns whether the timer has started a new stage or changed direction. */
	public function resumeTimer(bool $hydrating) : bool{
		$changed = $this->hydrating !== $hydrating;
		if($changed || $this->stageEnd === null){
			$remainingTicks = $changed ? DriedGhastBlock::REHYDRATION_STAGE_TICKS : $this->remainingTicks;
			$this->stageEnd = $this->position->getWorld()->getServer()->getTick() + $remainingTicks;
			$this->hydrating = $hydrating;
		}
		return $changed;
	}

	public function stopTimer() : void{
		$this->hydrating = null;
		$this->stageEnd = null;
		$this->remainingTicks = 0;
	}
}
