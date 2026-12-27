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

namespace pocketmine\event\player;

use pocketmine\entity\projectile\FishingHook;
use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;
use pocketmine\item\Item;
use pocketmine\player\Player;

/**
 * Called when a player reels in a fishing hook. Cancellation keeps the hook in place.
 * Casting uses ProjectileLaunchEvent.
 */
final class PlayerFishEvent extends PlayerEvent implements Cancellable{
	use CancellableTrait;

	public function __construct(
		Player $player,
		private FishingHook $hook,
		private ?Item $caughtItem,
		private int $xpDropAmount
	){
		$this->player = $player;
		$this->setXpDropAmount($xpDropAmount);
	}

	public function getHook() : FishingHook{
		return $this->hook;
	}

	/**
	 * Returns the item caught, if any. The hooked entity is available via the hook's target.
	 */
	public function getCaughtItem() : ?Item{
		return $this->caughtItem !== null ? clone $this->caughtItem : null;
	}

	public function setCaughtItem(?Item $item) : void{
		$this->caughtItem = $item !== null ? clone $item : null;
	}

	public function getXpDropAmount() : int{
		return $this->xpDropAmount;
	}

	public function setXpDropAmount(int $amount) : void{
		if($amount < 0){
			throw new \InvalidArgumentException("XP drop amount cannot be negative");
		}
		$this->xpDropAmount = $amount;
	}
}
