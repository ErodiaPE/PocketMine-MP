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

use pocketmine\data\runtime\RuntimeDataDescriber;

class Arrow extends Item{

	private ?PotionType $potionType = null;

	protected function describeState(RuntimeDataDescriber $w) : void{
		$tipped = $this->potionType !== null;
		$w->bool($tipped);
		if($tipped){
			$type = $this->potionType ?? PotionType::WATER;
			$w->enum($type);
			$this->potionType = $type;
		}else{
			$this->potionType = null;
		}
	}

	/**
	 * Returns the potion applied to this arrow, or null if this is a regular arrow.
	 */
	public function getPotionType() : ?PotionType{ return $this->potionType; }

	/**
	 * @return $this
	 */
	public function setPotionType(?PotionType $type) : self{
		$this->potionType = $type;
		return $this;
	}
}
