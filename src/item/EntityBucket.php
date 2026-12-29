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

use pocketmine\block\Block;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;

final class EntityBucket extends Item{

	public function __construct(
		ItemIdentifier $identifier,
		string $name,
		private readonly string $entityTypeId
	){
		parent::__construct($identifier, $name);
	}

	/** Returns the Bedrock identifier of the entity carried by this bucket. */
	public function getEntityTypeId() : string{
		return $this->entityTypeId;
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	/** Sulfur cubes are carried in a dry bucket. */
	public function getWaterBucket() : ?LiquidBucket{
		return $this->entityTypeId === EntityIds::SULFUR_CUBE ? null : VanillaItems::WATER_BUCKET();
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		return $this->getWaterBucket()?->emptyInto($this, $player, $blockReplace, $blockClicked, $face, $returnedItems) ?? ItemUseResult::NONE;
	}
}
