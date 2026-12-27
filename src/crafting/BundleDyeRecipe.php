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

namespace pocketmine\crafting;

use pocketmine\item\Bundle;
use pocketmine\item\Dye;
use pocketmine\item\Item;

/** @internal */
final class BundleDyeRecipe extends ShapelessRecipe{

	public function __construct(Bundle $input, Dye $dye, private Bundle $result){
		parent::__construct([new ExactRecipeIngredient($input), new ExactRecipeIngredient($dye)], [$result], ShapelessRecipeType::CRAFTING);
		$this->result = clone $result;
	}

	/** @param Item[] $items */
	public function getResultForInputs(array $items) : ?Bundle{
		$source = null;
		foreach($items as $item){
			if($item instanceof Bundle){
				if($source !== null || $item->getCount() !== 1 || !$this->getIngredientList()[0]->accepts($item)){
					return null;
				}
				$source = $item;
			}
		}

		if($source === null){
			return null;
		}
		$result = clone $this->result;
		$result->setNamedTag($source->getNamedTag());
		return $result;
	}

	public function getResultsFor(CraftingGrid $grid) : array{
		$result = $this->getResultForInputs($grid->getContents());
		return $result !== null ? [$result] : [];
	}
}
