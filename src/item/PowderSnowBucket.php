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
use pocketmine\block\VanillaBlocks;
use pocketmine\event\player\PlayerBucketEmptyEvent;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\sound\CauldronFillPowderSnowSound;

class PowderSnowBucket extends Item{

	public function getMaxStackSize() : int{
		return 1;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		$world = $player->getWorld();
		$pos = clone $blockReplace->getPosition();
		if(!$blockReplace->canBeReplaced() || !$world->isInWorld($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ())){
			return ItemUseResult::NONE;
		}

		$ev = new PlayerBucketEmptyEvent($player, $blockReplace, $face, $this, VanillaItems::BUCKET(), $player->getInteractionHand());
		if(!Bucket::callBucketEvent($ev)){
			return ItemUseResult::FAIL;
		}

		$world->setBlock($pos, VanillaBlocks::POWDER_SNOW());
		//the cauldron powder snow sounds are the bucket ones
		$world->addSound($pos->add(0.5, 0.5, 0.5), new CauldronFillPowderSnowSound());

		$this->pop();
		$returnedItems[] = $ev->getItem();
		return ItemUseResult::SUCCESS;
	}
}
