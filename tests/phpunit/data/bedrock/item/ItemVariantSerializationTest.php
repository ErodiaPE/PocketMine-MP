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

namespace pocketmine\data\bedrock\item;

use PHPUnit\Framework\TestCase;
use pocketmine\block\utils\DyeColor;
use pocketmine\item\Item;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\world\format\io\GlobalBlockStateHandlers;

final class ItemVariantSerializationTest extends TestCase{

	public function testVariantsRoundTrip() : void{
		$this->assertRoundTrip(VanillaItems::ARROW(), ItemTypeNames::ARROW, 0);
		foreach(PotionType::cases() as $type){
			$this->assertRoundTrip(VanillaItems::ARROW()->setPotionType($type), ItemTypeNames::ARROW, null);
		}
		foreach(DyeColor::cases() as $color){
			$this->assertRoundTrip(VanillaItems::BALLOON()->setColor($color), ItemTypeNames::BALLOON, null);
		}
		$this->assertRoundTrip(VanillaItems::EMPTY_MAP()->setLocator(true), ItemTypeNames::EMPTY_MAP, 2);
		$this->assertRoundTrip(VanillaItems::OMINOUS_BOTTLE()->setAmplifier(4), ItemTypeNames::OMINOUS_BOTTLE, 4);
	}

	private function assertRoundTrip(Item $item, string $id, ?int $meta) : void{
		$data = (new ItemSerializer(GlobalBlockStateHandlers::getSerializer()))->serializeType($item);
		self::assertSame($id, $data->getName());
		if($meta !== null){
			self::assertSame($meta, $data->getMeta());
		}
		$result = (new ItemDeserializer(GlobalBlockStateHandlers::getDeserializer()))->deserializeType($data);
		self::assertTrue($item->equalsExact($result));
	}
}
