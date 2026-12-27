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

use pocketmine\block\utils\Lightable;
use pocketmine\block\utils\LightableTrait;
use pocketmine\block\utils\RedstonePower;
use pocketmine\block\utils\RedstoneSignalEmitter;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\math\Facing;

class RedstoneTorch extends Torch implements Lightable, RedstoneSignalEmitter{
	use LightableTrait;

	public function __construct(BlockIdentifier $idInfo, string $name, BlockTypeInfo $typeInfo){
		$this->lit = true;
		parent::__construct($idInfo, $name, $typeInfo);
	}

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		parent::describeBlockOnlyState($w);
		$w->bool($this->lit);
	}

	public function getLightLevel() : int{
		return $this->lit ? 7 : 0;
	}

	private function shouldBeLit() : bool{
		$support = $this->getSide(Facing::opposite($this->facing));
		return RedstonePower::getOutput($support, $this->facing) === 0 &&
			(!RedstonePower::isConductor($support) || RedstonePower::getConductedPower($support, false, $this->facing) === 0);
	}

	public function onNearbyBlockChange() : void{
		parent::onNearbyBlockChange();
		if($this->lit !== $this->shouldBeLit()){
			$this->position->getWorld()->scheduleDelayedBlockUpdate($this->position, 2);
		}
	}

	public function onScheduledUpdate() : void{
		if($this->lit !== $this->shouldBeLit()){
			$this->position->getWorld()->setBlock($this->position, $this->setLit(!$this->lit));
		}
	}
}
