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

namespace pocketmine\entity\animation;

use pocketmine\entity\Living;
use pocketmine\inventory\Hand;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\types\ActorEvent;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\player\Player;

final class ArmSwingAnimation implements Animation{

	//TODO: not sure if this should be constrained to humanoids, but we don't have any concept of that right now
	public function __construct(private Living $entity, private Hand $hand = Hand::MAINHAND){}

	public function encode() : array{
		if($this->entity instanceof Player){
			$hand = $this->hand === Hand::OFFHAND ? HandSlot::OFFHAND : HandSlot::MAINHAND;
			return [AnimatePacket::create($this->entity->getId(), AnimatePacket::ACTION_SWING_ARM, hand: $hand)];
		}
		return [
			ActorEventPacket::create($this->entity->getId(), ActorEvent::ARM_SWING, 0, null)
		];
	}
}
