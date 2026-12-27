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
use pocketmine\block\BlockTypeIds;
use pocketmine\block\BubbleColumn;
use pocketmine\block\Liquid;
use pocketmine\block\PowderSnow;
use pocketmine\block\VanillaBlocks;
use pocketmine\event\player\PlayerBucketFillEvent;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\sound\CauldronEmptyPowderSnowSound;

class Bucket extends Item{

	public function getMaxStackSize() : int{
		return 16;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		$waterlogged = $blockClicked->canBeWaterlogged() ? $blockClicked->getWater() : null;
		if($blockClicked instanceof PowderSnow){
			$resultItem = VanillaItems::POWDER_SNOW_BUCKET();
			//the cauldron powder snow sounds are the bucket ones
			$sound = new CauldronEmptyPowderSnowSound();
		}else{
			//a bubble column is a water source
			$liquid = $blockClicked instanceof BubbleColumn ? VanillaBlocks::WATER() : ($waterlogged ?? $blockClicked);
			if(!($liquid instanceof Liquid) || !$liquid->isSource()){
				return ItemUseResult::NONE;
			}
			$resultItem = match($liquid->getTypeId()){
				BlockTypeIds::LAVA => VanillaItems::LAVA_BUCKET(),
				BlockTypeIds::WATER => VanillaItems::WATER_BUCKET(),
				default => null
			};
			if($resultItem === null){
				return ItemUseResult::FAIL;
			}
			$sound = $liquid->getBucketFillSound();
		}

		$ev = new PlayerBucketFillEvent($player, $waterlogged !== null ? $blockClicked : $blockReplace, $face, $this, $resultItem, $player->getInteractionHand());
		$ev->call();
		if($ev->isCancelled()){
			return ItemUseResult::FAIL;
		}

		$pos = $blockClicked->getPosition();
		if($waterlogged !== null){
			if(!$player->getWorld()->setWaterloggingAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), null)){
				return ItemUseResult::FAIL;
			}
		}else{
			$player->getWorld()->setBlock($pos, VanillaBlocks::AIR());
		}
		$player->getWorld()->addSound($blockClicked->getPosition()->add(0.5, 0.5, 0.5), $sound);

		$this->pop();
		$returnedItems[] = $ev->getItem();
		return ItemUseResult::SUCCESS;
	}
}
