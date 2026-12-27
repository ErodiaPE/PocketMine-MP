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

use PHPUnit\Framework\TestCase;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects as Effects;
use pocketmine\item\PotionType as Potion;
use function array_map;
use function in_array;

final class PotionTypeTest extends TestCase{

	public function testImplementedDrinkablePotionEffectsMatchBedrock() : void{
		// Effect types, durations in ticks and amplifiers measured on Bedrock 1.26.70.3.
		$expected = [];
		foreach([Potion::WATER, Potion::MUNDANE, Potion::LONG_MUNDANE, Potion::THICK, Potion::AWKWARD] as $potion){
			$expected[$potion->name] = [];
		}

		foreach([
			[Effects::NIGHT_VISION(), [[Potion::NIGHT_VISION, 3600], [Potion::LONG_NIGHT_VISION, 9600]]],
			[Effects::INVISIBILITY(), [[Potion::INVISIBILITY, 3600], [Potion::LONG_INVISIBILITY, 9600]]],
			[Effects::JUMP_BOOST(), [[Potion::LEAPING, 3600], [Potion::LONG_LEAPING, 9600], [Potion::STRONG_LEAPING, 1800, 1]]],
			[Effects::FIRE_RESISTANCE(), [[Potion::FIRE_RESISTANCE, 3600], [Potion::LONG_FIRE_RESISTANCE, 9600]]],
			[Effects::SPEED(), [[Potion::SWIFTNESS, 3600], [Potion::LONG_SWIFTNESS, 9600], [Potion::STRONG_SWIFTNESS, 1800, 1]]],
			[Effects::SLOWNESS(), [[Potion::SLOWNESS, 1800], [Potion::LONG_SLOWNESS, 4800], [Potion::STRONG_SLOWNESS, 400, 3]]],
			[Effects::WATER_BREATHING(), [[Potion::WATER_BREATHING, 3600], [Potion::LONG_WATER_BREATHING, 9600]]],
			[Effects::INSTANT_HEALTH(), [[Potion::HEALING, 1], [Potion::STRONG_HEALING, 1, 1]]],
			[Effects::INSTANT_DAMAGE(), [[Potion::HARMING, 1], [Potion::STRONG_HARMING, 1, 1]]],
			[Effects::POISON(), [[Potion::POISON, 900], [Potion::LONG_POISON, 2400], [Potion::STRONG_POISON, 450, 1]]],
			[Effects::REGENERATION(), [[Potion::REGENERATION, 900], [Potion::LONG_REGENERATION, 2400], [Potion::STRONG_REGENERATION, 450, 1]]],
			[Effects::STRENGTH(), [[Potion::STRENGTH, 3600], [Potion::LONG_STRENGTH, 9600], [Potion::STRONG_STRENGTH, 1800, 1]]],
			[Effects::WEAKNESS(), [[Potion::WEAKNESS, 1800], [Potion::LONG_WEAKNESS, 4800]]],
			[Effects::WITHER(), [[Potion::WITHER, 800, 1]]],
			[Effects::SLOW_FALLING(), [[Potion::SLOW_FALLING, 1800], [Potion::LONG_SLOW_FALLING, 4800]]],
		] as [$effect, $variants]){
			foreach($variants as $variant){
				[$potion, $duration] = $variant;
				$expected[$potion->name] = [[$effect, $duration, $variant[2] ?? 0]];
			}
		}

		foreach([
			[Potion::TURTLE_MASTER, 400, 3, 2],
			[Potion::LONG_TURTLE_MASTER, 800, 3, 2],
			[Potion::STRONG_TURTLE_MASTER, 400, 5, 3],
		] as [$potion, $duration, $slowness, $resistance]){
			$expected[$potion->name] = [
				[Effects::SLOWNESS(), $duration, $slowness],
				[Effects::RESISTANCE(), $duration, $resistance],
			];
		}

		// These types currently have Bedrock IDs only. Move each into the
		// measured cases above when the engine implements its effect.
		$pending = [
			Potion::WIND_CHARGED, Potion::WEAVING, Potion::OOZING,
			Potion::INFESTED, Potion::FREEZING, Potion::LONG_FREEZING
		];
		foreach(Potion::cases() as $potion){
			if(in_array($potion, $pending, true)){
				self::assertSame([], $potion->getEffects(), $potion->name);
				continue;
			}
			self::assertArrayHasKey($potion->name, $expected);
			$actual = array_map(
				static fn(EffectInstance $instance) => [$instance->getType(), $instance->getDuration(), $instance->getAmplifier()],
				$potion->getEffects()
			);
			self::assertSame($expected[$potion->name], $actual, $potion->name);
			unset($expected[$potion->name]);
		}
		self::assertSame([], $expected);
	}

	public function testPeriodicEffectIntervalsMatchBedrock() : void{
		foreach([
			[Effects::POISON(), 25, 12],
			[Effects::FATAL_POISON(), 25, 12],
			[Effects::REGENERATION(), 50, 25],
			[Effects::WITHER(), 40, 20],
		] as [$type, $levelOneInterval, $levelTwoInterval]){
			self::assertSame($levelOneInterval, $type->getApplyInterval(new EffectInstance($type, 203, 0)));
			self::assertSame($levelTwoInterval, $type->getApplyInterval(new EffectInstance($type, 203, 1)));
		}
	}
}
