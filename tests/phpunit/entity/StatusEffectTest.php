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

namespace pocketmine\entity;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;

final class StatusEffectTest extends TestCase{

	public function testHungerExhaustionPerTick() : void{
		foreach([0 => 0.5, 1 => 1.0] as $amplifier => $expected){
			$human = StatusEffectTestHuman::create();
			$effects = $human->getEffects();
			$effects->add(new EffectInstance(VanillaEffects::HUNGER(), 100, $amplifier));
			for($i = 0; $i < 100; ++$i){
				$effects->tick();
			}
			self::assertEqualsWithDelta($expected, $human->getHungerManager()->getExhaustion(), 1e-8);
			self::assertEqualsWithDelta(5.0, $human->getHungerManager()->getSaturation(), 1e-8);
		}
	}

	public function testMovementModifiersWhileImmobilized() : void{
		$human = StatusEffectTestHuman::create();
		$effects = $human->getEffects();
		$human->setMovementSpeed(0.25);
		$effects->add(new EffectInstance(VanillaEffects::SLOWNESS(), 2, 6));
		self::assertSame(0.0, $human->getMovementSpeed());
		$human->setSprinting();
		$effects->add(new EffectInstance(VanillaEffects::SPEED(), 3, 1));
		$effects->tick();
		self::assertSame(0.0, $human->getMovementSpeed());
		$effects->tick();
		self::assertEqualsWithDelta(0.25 * 1.3 * 1.4, $human->getMovementSpeed(), 1e-8);
		$effects->tick();
		$human->setSprinting(false);
		self::assertEqualsWithDelta(0.25, $human->getMovementSpeed(), 1e-8);
	}

	public function testReplacingSlownessAndChangingBaseSpeed() : void{
		$human = StatusEffectTestHuman::create();
		$effects = $human->getEffects();
		$effects->add(new EffectInstance(VanillaEffects::SLOWNESS(), 50, 1));
		self::assertEqualsWithDelta(0.07, $human->getMovementSpeed(), 1e-8);
		$effects->add(new EffectInstance(VanillaEffects::SLOWNESS(), 50, 255));
		$human->setMovementSpeed(0.2);
		self::assertSame(0.0, $human->getMovementSpeed());
		$effects->remove(VanillaEffects::SLOWNESS());
		self::assertSame(0.2, $human->getMovementSpeed());
	}
}

final class StatusEffectTestHuman extends Human{
	public static function create() : self{
		$human = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$human->attributeMap = new AttributeMap();
		$human->addAttributes();
		$human->effectManager = new EffectManager($human);
		$human->hungerManager = new HungerManager($human);
		return $human;
	}

	public function __destruct(){}
}
