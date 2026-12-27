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
use pocketmine\event\player\PlayerBucketEvent;
use pocketmine\event\player\PlayerBucketFillEvent;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use pocketmine\world\sound\CauldronEmptyPowderSnowSound;

class Bucket extends Item{

	public function getMaxStackSize() : int{
		return 16;
	}

	/** @internal Do not exchange a bucket if a listener replaced either layer of the target. */
	public static function callBucketEvent(PlayerBucketEvent $event) : bool{
		$target = $event->getBlockClicked();
		$position = $target->getPosition();
		$world = $event->getPlayer()->getWorld();
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();
		$stateId = $world->getBlockStateIdAt($x, $y, $z);
		if($stateId === null || !$world->getBlockAt($x, $y, $z)->isSameState($target)){
			return false;
		}
		$liquidStateId = $world->getWaterloggingAt($x, $y, $z)?->getStateId();
		$event->call();
		return !$event->isCancelled() && $event->getPlayer()->getWorld() === $world &&
			$world->getBlockStateIdAt($x, $y, $z) === $stateId &&
			$world->getWaterloggingAt($x, $y, $z)?->getStateId() === $liquidStateId &&
			!$world->isChunkLocked($x >> Chunk::COORD_BIT_SIZE, $z >> Chunk::COORD_BIT_SIZE);
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		$world = $player->getWorld();
		$pos = clone $blockClicked->getPosition();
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

		$ev = new PlayerBucketFillEvent($player, $blockClicked, $face, $this, $resultItem, $player->getInteractionHand());
		if(!self::callBucketEvent($ev)){
			return ItemUseResult::FAIL;
		}

		if($waterlogged !== null){
			if(!$world->setWaterloggingAt($pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), null)){
				return ItemUseResult::FAIL;
			}
		}else{
			$world->setBlock($pos, VanillaBlocks::AIR());
		}
		$world->addSound($pos->add(0.5, 0.5, 0.5), $sound);

		$this->pop();
		$returnedItems[] = $ev->getItem();
		return ItemUseResult::SUCCESS;
	}
}
