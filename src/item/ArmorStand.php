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
use pocketmine\entity\ArmorStand as ArmorStandEntity;
use pocketmine\entity\Location;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\LevelEventPacket;
use pocketmine\network\mcpe\protocol\types\LevelEvent;
use pocketmine\player\Player;
use pocketmine\world\format\Chunk;
use function floor;

final class ArmorStand extends Item{

	public function getMaxStackSize() : int{
		return 16;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		if($face === Facing::DOWN || $this->isNull() || $player->isSpectator()){
			return ItemUseResult::FAIL;
		}

		$base = $blockClicked->canBeReplaced() ? $blockClicked : $blockReplace;
		$pos = $base->getPosition();
		$world = $player->getWorld();
		$x = $pos->getFloorX();
		$y = $pos->getFloorY();
		$z = $pos->getFloorZ();
		$chunkX = $x >> Chunk::COORD_BIT_SIZE;
		$chunkZ = $z >> Chunk::COORD_BIT_SIZE;
		if($pos->getWorld() !== $world || !$world->isInWorld($x, $y, $z) || !$world->isInWorld($x, $y + 1, $z) ||
			!$world->isChunkLoaded($chunkX, $chunkZ) || $world->isChunkLocked($chunkX, $chunkZ) ||
			!$world->getBlockAt($x, $y, $z)->canBeReplaced() || !$world->getBlockAt($x, $y + 1, $z)->canBeReplaced()){
			return ItemUseResult::FAIL;
		}

		$radius = ArmorStandEntity::WIDTH / 2;
		$bounds = new AxisAlignedBB($x + 0.5 - $radius, $y, $z + 0.5 - $radius, $x + 0.5 + $radius, $y + ArmorStandEntity::HEIGHT, $z + 0.5 + $radius);
		if($world->getCollisionBlocks($bounds, true) !== [] || $world->getNearbyEntities($bounds) !== []){
			return ItemUseResult::FAIL;
		}

		$hand = $player->getInteractionHand();
		$inventory = $hand->getInventory($player);
		$slot = $inventory->getHeldItemIndex();
		$held = $inventory->getItem($slot);
		if(!$held->equalsExact($this)){
			return ItemUseResult::FAIL;
		}

		$yaw = floor(($player->getLocation()->yaw + 180.0 + 22.5) / 45.0) * 45.0;
		$location = new Location($x + 0.5, $y, $z + 0.5, $world, $yaw, 0.0);
		$stand = new ArmorStandEntity($location);
		if($player->getWorld() !== $world || $player->isSpectator() || $player->getInteractionHand() !== $hand ||
			$inventory->getHeldItemIndex() !== $slot || !$inventory->getItem($slot)->equalsExact($held)){
			$stand->close();
			return ItemUseResult::FAIL;
		}
		if($this->hasCustomName()){
			$stand->setNameTag($this->getCustomName());
		}

		// Commit to the selected slot before listeners or outbound packets can change the active hand.
		if($player->hasFiniteResources()){
			$held->pop();
			$inventory->setItem($slot, $held);
		}
		if(!$stand->isClosed() && !$stand->isFlaggedForDespawn() && $stand->isAlive()){
			$stand->spawnToAll();
			$world->broadcastPacketToViewers($location, LevelEventPacket::create(LevelEvent::SOUND_ARMOR_STAND_PLACE, 0, $location));
		}
		return ItemUseResult::SUCCESS;
	}
}
