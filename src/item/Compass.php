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

class Compass extends Item{

	/**
	 * @param Item[] &$returnedItems
	 */
	public static function bindToLodestone(Compass &$item, int $handle, bool $finiteResources, array &$returnedItems) : void{
		if($item instanceof LodestoneCompass && $item->getTrackingHandle() === $handle){
			return;
		}

		$linked = VanillaItems::LODESTONE_COMPASS();
		$linked->setNamedTag((clone $item->getNamedTag())->setInt(LodestoneCompass::TAG_TRACKING_HANDLE, $handle));
		if($item->getCount() === 1){
			$item = $linked;
		}else{
			if($finiteResources){
				$item->setCount($item->getCount() - 1);
			}
			$returnedItems[] = $linked;
		}
	}
}
