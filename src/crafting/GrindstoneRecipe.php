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

use pocketmine\item\Durable;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use function intdiv;
use function max;

final class GrindstoneRecipe{

	private static function isCurse(Enchantment $enchantment) : bool{
		return $enchantment === VanillaEnchantments::BINDING() || $enchantment === VanillaEnchantments::VANISHING();
	}

	/** @return array{Item, int}|null */
	public static function calculate(Item $first, Item $second) : ?array{
		if($first->isNull()){
			$first = $second;
			$second = VanillaItems::AIR();
		}
		if($first->isNull()){
			return null;
		}

		$result = (clone $first)->setCount(1);
		if(!$second->isNull()){
			if(!$result instanceof Durable || !$second instanceof Durable || $result->getStateId() !== $second->getStateId()){
				return null;
			}
			$maximum = $result->getMaxDurability();
			$result->setDamage(max(0, $result->getDamage() + $second->getDamage() - $maximum - intdiv($maximum, 20)));
			foreach($second->getEnchantments() as $enchantment){
				$type = $enchantment->getType();
				if(self::isCurse($type) && $enchantment->getLevel() > $result->getEnchantmentLevel($type)){
					$result->addEnchantment($enchantment);
				}
			}
		}

		$experience = 0;
		foreach([$first, $second] as $input){
			foreach($input->getEnchantments() as $enchantment){
				$type = $enchantment->getType();
				if(!self::isCurse($type)){
					$experience += max(1, $type->getMinEnchantingPower($enchantment->getLevel()));
					$result->removeEnchantment($type);
				}
			}
		}
		if($second->isNull() && $experience === 0){
			return null;
		}

		$tag = clone $result->getNamedTag();
		$tag->removeTag("RepairCost");
		if($result->getTypeId() === ItemTypeIds::ENCHANTED_BOOK && !$result->hasEnchantments()){
			$result = VanillaItems::BOOK();
		}
		$result->setNamedTag($tag);
		return [$result, $experience];
	}
}
