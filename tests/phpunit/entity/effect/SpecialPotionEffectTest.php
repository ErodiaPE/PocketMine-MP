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

namespace pocketmine\entity\effect;

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\EffectIdMap;
use pocketmine\entity\Entity;
use pocketmine\entity\Human;
use pocketmine\entity\Location;
use pocketmine\entity\projectile\SplashPotion;
use pocketmine\entity\Skin;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\ProjectileHitEntityEvent;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\item\PotionType;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\RayTraceResult;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\FloatMetadataProperty;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\world\World;

final class SpecialPotionEffectTest extends TestCase{

	private function createWorld(?Server $server = null) : World&Stub{
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn($server ?? self::createStub(Server::class));
		$world->method("isLoaded")->willReturn(true);
		$world->method("isInWorld")->willReturn(true);
		$world->method("isChunkLoaded")->willReturn(true);
		return $world;
	}

	private function createHuman(World $world, float $x = 0.0) : Human{
		Timings::init();
		$human = new Human(new Location($x, 64, 0, $world, 0, 0), new Skin("test", \str_repeat("\x00", 64 * 64 * 4)));
		(new \ReflectionProperty(Entity::class, "justCreated"))->setValue($human, false);
		return $human;
	}

	public function testEffectIdsAndCommandNames() : void{
		foreach([
			32 => [VanillaEffects::WIND_CHARGED(), "wind_charged"],
			33 => [VanillaEffects::WEAVING(), "weaving"],
			34 => [VanillaEffects::OOZING(), "oozing"],
			35 => [VanillaEffects::INFESTED(), "infested"],
			38 => [VanillaEffects::FREEZING(), "freezing"]
		] as $id => [$type, $name]){
			self::assertSame($type, EffectIdMap::getInstance()->fromId($id));
			self::assertSame($id, EffectIdMap::getInstance()->toId($type));
			self::assertSame($type, StringToEffectParser::getInstance()->parse("minecraft:" . $name));
		}
	}

	public function testFreezeBuildsUpAndRefreshDoesNotThaw() : void{
		$world = $this->createWorld();
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());
		$human = $this->createHuman($world);
		$effects = $human->getEffects();
		$startingSpeed = $human->getMovementSpeed();
		$health = $human->getHealth();

		$human->consumeObject(VanillaItems::POTION()->setType(PotionType::FREEZING));
		for($tick = 0; $tick < 139; ++$tick){
			$effects->tick();
		}
		self::assertSame($health, $human->getHealth());
		self::assertLessThan($startingSpeed, $human->getMovementSpeed());

		$human->consumeObject(VanillaItems::POTION()->setType(PotionType::LONG_FREEZING));
		$effects->tick();
		self::assertSame($health - 1.5, $human->getHealth());
		$damage = $human->getLastDamageCause();
		self::assertInstanceOf(EntityDamageEvent::class, $damage);
		self::assertSame(EntityDamageEvent::CAUSE_FREEZING, $damage->getCause());
		self::assertFalse($damage->canBeReducedByArmor());
		self::assertSame("death.attack.freeze", PlayerDeathEvent::deriveMessage("test", $damage)->getText());
		self::assertEqualsWithDelta($startingSpeed / 2, $human->getMovementSpeed(), 1e-8);
		self::assertEquals(new FloatMetadataProperty(1.0), $human->getNetworkProperties()->getAll()[EntityMetadataProperties::FREEZING_EFFECT_STRENGTH]);

		$effects->remove(VanillaEffects::FREEZING());
		self::assertEqualsWithDelta($startingSpeed, $human->getMovementSpeed(), 1e-8);
		self::assertEquals(new FloatMetadataProperty(0.0), $human->getNetworkProperties()->getAll()[EntityMetadataProperties::FREEZING_EFFECT_STRENGTH]);
	}

	public function testSplashDurationAtDirectHitAndAtDistance() : void{
		$world = $this->createWorld();
		$direct = $this->createHuman($world);
		$nearby = $this->createHuman($world, 2.0);
		$world->method("getCollidingEntities")->willReturn([$direct, $nearby]);
		$origin = Location::fromObject($direct->getEyePos(), $world);
		$evaluator = new \ReflectionMethod(SplashPotion::class, "onHit");
		foreach([
			[PotionType::WIND_CHARGED, VanillaEffects::WIND_CHARGED(), 3600],
			[PotionType::WEAVING, VanillaEffects::WEAVING(), 3600],
			[PotionType::OOZING, VanillaEffects::OOZING(), 3600],
			[PotionType::INFESTED, VanillaEffects::INFESTED(), 3600],
			[PotionType::FREEZING, VanillaEffects::FREEZING(), 900],
			[PotionType::LONG_FREEZING, VanillaEffects::FREEZING(), 1800],
			[PotionType::POISON, VanillaEffects::POISON(), 675]
		] as [$potionType, $effectType, $ticks]){
			$potion = new SplashPotion($origin, null, $potionType);
			$hit = new ProjectileHitEntityEvent($potion, new RayTraceResult($direct->getBoundingBox(), Facing::UP, $origin), $direct);
			$evaluator->invoke($potion, $hit);
			self::assertSame($ticks, $direct->getEffects()->get($effectType)?->getDuration());
			self::assertSame((int) \round($ticks / 2), $nearby->getEffects()->get($effectType)?->getDuration());
		}
	}

	public function testLeatherPreventsFreezingWithoutRemovingTheEffect() : void{
		$world = $this->createWorld();
		$world->method("getBlock")->willReturn(VanillaBlocks::AIR());
		$human = $this->createHuman($world);
		$effects = $human->getEffects();
		$startingSpeed = $human->getMovementSpeed();
		$health = $human->getHealth();

		$human->getArmorInventory()->setBoots(VanillaItems::LEATHER_BOOTS());
		$effects->add(new EffectInstance(VanillaEffects::FREEZING(), 400));
		for($tick = 0; $tick < 140; ++$tick){
			$effects->tick();
		}
		self::assertTrue($effects->has(VanillaEffects::FREEZING()));
		self::assertSame($health, $human->getHealth());
		self::assertSame($startingSpeed, $human->getMovementSpeed());
	}

	public function testPowderSnowDoesNotInflictAnAdditionalHitWithPotionFreezing() : void{
		$tick = 0;
		$server = self::createStub(Server::class);
		$server->method("getTick")->willReturnCallback(static function() use (&$tick) : int{
			return $tick;
		});
		$world = $this->createWorld($server);
		$snow = VanillaBlocks::POWDER_SNOW();
		$snow->position($world, 0, 64, 0);
		$world->method("getBlock")->willReturn($snow);
		$human = $this->createHuman($world);
		$effects = $human->getEffects();
		$effects->add(new EffectInstance(VanillaEffects::FREEZING(), 400));
		$snow->onEntityInside($human);
		for($tick = 1; $tick < 140; ++$tick){
			$snow->onEntityInside($human);
			$effects->tick();
		}

		$snow->onEntityInside($human);
		self::assertNull($human->getLastDamageCause());
		$effects->tick();
		self::assertSame(1.5, $human->getLastDamageCause()?->getBaseDamage());
	}

	public function testWindTriggersOnceOnDeathAndDoesNotHarmNearbyLivingEntities() : void{
		$world = $this->createWorld();
		$source = $this->createHuman($world);
		$nearby = $this->createHuman($world, 1.0);
		$far = $this->createHuman($world, 3.5);
		$world->method("getNearbyEntities")->willReturn([$nearby, $far]);
		$source->consumeObject(VanillaItems::POTION()->setType(PotionType::WIND_CHARGED));
		$health = $nearby->getHealth();

		$source->kill();
		$motion = $nearby->getMotion();
		self::assertGreaterThan(0, $motion->x);
		self::assertGreaterThan(0, $motion->y);
		self::assertSame(0.0, $far->getMotion()->lengthSquared());
		self::assertSame($health, $nearby->getHealth());

		$source->kill();
		self::assertEquals($motion, $nearby->getMotion());
	}

	public function testTotemPreventsTheWindBurst() : void{
		$world = $this->createWorld();
		$source = $this->createHuman($world);
		$nearby = $this->createHuman($world, 1.0);
		$world->method("getNearbyEntities")->willReturn([$nearby]);
		$source->consumeObject(VanillaItems::POTION()->setType(PotionType::WIND_CHARGED));
		$source->getInventory()->setItemInHand(VanillaItems::TOTEM());

		$source->attack(new EntityDamageEvent($source, EntityDamageEvent::CAUSE_MAGIC, 100));
		self::assertTrue($source->isAlive());
		self::assertTrue($source->getInventory()->getItemInHand()->isNull());
		self::assertSame(0.0, $nearby->getMotion()->lengthSquared());
	}

	public function testWeavingCreatesOnlySupportedCobwebs() : void{
		$world = $this->createWorld();
		$webs = [];
		$world->method("getBlockAt")->willReturnCallback(static function(int $x, int $y, int $z) use ($world) : Block{
			$block = $y === 63 ? VanillaBlocks::STONE() : VanillaBlocks::AIR();
			$block->position($world, $x, $y, $z);
			return $block;
		});
		$world->method("setBlock")->willReturnCallback(static function(Vector3 $position, Block $block) use (&$webs) : void{
			self::assertSame(64, $position->getFloorY());
			self::assertSame(BlockTypeIds::COBWEB, $block->getTypeId());
			$webs[$position->getFloorX() . ":" . $position->getFloorZ()] = true;
		});
		$source = $this->createHuman($world);
		$source->consumeObject(VanillaItems::POTION()->setType(PotionType::WEAVING));
		$source->kill();

		self::assertGreaterThanOrEqual(2, \count($webs));
		self::assertLessThanOrEqual(3, \count($webs));
	}
}
