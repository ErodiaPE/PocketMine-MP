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

namespace pocketmine\entity\effect;

use PHPUnit\Framework\TestCase;
use pocketmine\data\bedrock\EffectIdMap;
use pocketmine\data\bedrock\EffectIds;
use pocketmine\item\PotionType;
use pocketmine\lang\KnownTranslationKeys;
use pocketmine\lang\Translatable;

final class SlowFallingEffectTest extends TestCase{
	public function testRegisteredEffect() : void{
		$effect = VanillaEffects::SLOW_FALLING();
		self::assertSame($effect, EffectIdMap::getInstance()->fromId(EffectIds::SLOW_FALLING));
		self::assertSame($effect, StringToEffectParser::getInstance()->parse("minecraft:slow_falling"));
		$name = $effect->getName();
		self::assertInstanceOf(Translatable::class, $name);
		self::assertSame(KnownTranslationKeys::POTION_SLOWFALLING, $name->getText());
	}

	public function testPotionDurations() : void{
		$effect = VanillaEffects::SLOW_FALLING();
		foreach([[PotionType::SLOW_FALLING, 1800], [PotionType::LONG_SLOW_FALLING, 4800]] as [$potion, $ticks]){
			$effects = $potion->getEffects();
			self::assertCount(1, $effects);
			self::assertSame($effect, $effects[0]->getType());
			self::assertSame($ticks, $effects[0]->getDuration());
			self::assertSame(0, $effects[0]->getAmplifier());
		}
	}
}
