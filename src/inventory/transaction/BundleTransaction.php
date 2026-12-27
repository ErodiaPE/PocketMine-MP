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

namespace pocketmine\inventory\transaction;

use pocketmine\inventory\transaction\action\InventoryAction;
use pocketmine\item\Bundle;
use pocketmine\item\Item;
use pocketmine\player\Player;

/** @internal */
final class BundleTransaction extends WorkstationTransaction{

	/**
	 * @param InventoryAction[] $actions
	 * @phpstan-param (\Closure() : bool)|null $canExecute
	 */
	public function __construct(Player $source, array $actions, private ?\Closure $canExecute = null){
		parent::__construct($source, $actions);
	}

	public function validate() : void{
		if($this->source->isSpectator() || ($this->canExecute !== null && !($this->canExecute)())){
			throw new TransactionValidationException("The bundle is no longer accessible");
		}
		parent::validate();
	}

	protected function getItemsForBalance(Item $item) : array{
		if(!$item instanceof Bundle){
			return [$item];
		}
		$shell = clone $item;
		$shell->clearContents();
		$result = [$shell];
		foreach($item->getContents() as $content){
			foreach($this->getItemsForBalance($content) as $component){
				$result[] = $component->setCount($component->getCount() * $item->getCount());
			}
		}
		return $result;
	}
}
