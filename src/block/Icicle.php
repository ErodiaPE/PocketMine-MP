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

use pocketmine\block\utils\SpikeGrowthTrait;
use pocketmine\data\runtime\RuntimeDataDescriber;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\BlockTransaction;
use pocketmine\world\Dimension;

class Icicle extends PointedDripstone{
	use SpikeGrowthTrait;

	private const MAX_GROWING_LENGTH = 5;
	private const GROWTH_SUPPORT = BlockTypeIds::PACKED_ICE;
	private const GROWS_STALAGMITES = false;

	/** Saved and sent to clients; no server behaviour is attached to it. */
	private bool $attached = false;

	protected function describeBlockOnlyState(RuntimeDataDescriber $w) : void{
		parent::describeBlockOnlyState($w);
		$w->bool($this->attached);
	}

	public function isAttached() : bool{ return $this->attached; }

	/** @return $this */
	public function setAttached(bool $attached) : self{
		$this->attached = $attached;
		return $this;
	}

	public function place(BlockTransaction $tx, Item $item, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, ?Player $player = null) : bool{
		$this->attached = true;
		return parent::place($tx, $item, $blockReplace, $blockClicked, $face, $clickVector, $player);
	}

	protected function canGrowAt(Block $target) : bool{
		$pos = $target->getPosition();
		$world = $pos->getWorld();
		return $world->getDimension() !== Dimension::NETHER &&
			$world->getBlockLightAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ()) < 5 &&
			$target->getSide(Facing::DOWN)->getTypeId() !== BlockTypeIds::MAGMA &&
			$target->getSide(Facing::DOWN, 2)->getTypeId() !== BlockTypeIds::MAGMA;
	}
}
