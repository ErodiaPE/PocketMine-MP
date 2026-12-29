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
use pocketmine\block\Lava;
use pocketmine\block\Liquid;
use pocketmine\block\Water;
use pocketmine\event\player\PlayerBucketEmptyEvent;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\Dimension;
use pocketmine\world\sound\FizzSound;

class LiquidBucket extends Item{
	private Liquid $liquid;

	public function __construct(ItemIdentifier $identifier, string $name, Liquid $liquid){
		parent::__construct($identifier, $name);
		$this->liquid = $liquid;
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	public function getFuelTime() : int{
		if($this->liquid instanceof Lava){
			return 20000;
		}

		return 0;
	}

	public function getFuelResidue() : Item{
		return VanillaItems::BUCKET();
	}

	/** @internal The clicked cell takes priority over the adjacent placement target. */
	public function canWaterlog(Block $block) : bool{
		return $this->liquid instanceof Water && $block->canBeWaterlogged() && $block->getWater()?->isSource() !== true;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		return $this->emptyInto($this, $player, $blockReplace, $blockClicked, $face, $returnedItems);
	}

	/**
	 * @internal Keep the original bucket for plugins and inventory reconciliation.
	 * @param Item[] $returnedItems
	 */
	public function emptyInto(self|EntityBucket $bucket, Player $player, Block $blockReplace, Block $blockClicked, int $face, array &$returnedItems) : ItemUseResult{
		$resultBlock = clone $this->liquid;
		if($this->canWaterlog($blockClicked)){
			$blockReplace = $blockClicked;
		}
		$waterlog = $resultBlock instanceof Water && $blockReplace->canBeWaterlogged();
		if($waterlog ? $blockReplace->getWater()?->isSource() === true : !$blockReplace->canBeReplaced()){
			return ItemUseResult::NONE;
		}

		$ev = new PlayerBucketEmptyEvent($player, $blockReplace, $face, $bucket, VanillaItems::BUCKET(), $player->getInteractionHand());
		$world = $player->getWorld();
		$pos = clone $blockReplace->getPosition();
		if(!Bucket::callBucketEvent($ev)){
			return ItemUseResult::FAIL;
		}

		$sound = $resultBlock->getBucketEmptySound();
		if($resultBlock instanceof Water && $world->getDimension() === Dimension::NETHER){
			$sound = new FizzSound();
		}elseif($waterlog){
			if(!$world->setWaterloggingAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $resultBlock->setStill(false))){
				return ItemUseResult::FAIL;
			}
		}else{
			$world->setBlock($pos, $resultBlock->getFlowingForm());
		}
		$world->addSound($pos->add(0.5, 0.5, 0.5), $sound);

		if(!$player->isCreative()){
			$bucket->pop();
			$returnedItems[] = $ev->getItem();
		}
		return ItemUseResult::SUCCESS;
	}

	public function getLiquid() : Liquid{
		return $this->liquid;
	}
}
