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

use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;

class Conduit extends Spawnable{
	use PreservedTagsTrait;

	private const PRESERVED_TAGS = ["Target", "Active"];

	private bool $active = false;

	public function isActive() : bool{
		return $this->active;
	}

	/** @internal Activation is derived from the surrounding frame and water. */
	public function setActive(bool $active) : void{
		if($this->active !== $active){
			$this->active = $active;
			$this->clearSpawnCompoundCache();
			$this->position->getWorld()->broadcastPacketToViewers($this->position, BlockActorDataPacket::create(
				BlockPosition::fromVector3($this->position),
				$this->getSerializedSpawnCompound()
			));
		}
	}

	protected function addAdditionalSpawnData(CompoundTag $nbt) : void{
		$nbt->setByte("Active", $this->active ? 1 : 0)->setLong("Target", -1);
	}
}
