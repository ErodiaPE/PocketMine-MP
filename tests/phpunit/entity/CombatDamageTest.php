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

use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\animation\Animation;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\Hand;
use pocketmine\inventory\PlayerCraftingInventory;
use pocketmine\inventory\PlayerCursorInventory;
use pocketmine\inventory\PlayerInventory;
use pocketmine\inventory\PlayerOffHandInventory;
use pocketmine\item\Armor;
use pocketmine\item\ArmorTypeInfo;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\BedrockExperiments;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\timings\Timings;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\GameRule;
use pocketmine\world\particle\SoulParticle;
use pocketmine\world\sound\Sound;
use pocketmine\world\World;
use pocketmine\world\WorldManager;

final class CombatDamageTest extends TestCase{
	private const DELTA = 1e-8;

	private World&Stub $world;
	private ?CombatDamagePlayer $damager = null;
	/** @var array<string, bool> */
	private array $gameRules = [];

	protected function setUp() : void{
		$server = self::createStub(Server::class);
		$server->method("getExperiments")->willReturn(new BedrockExperiments([], self::createStub(\Logger::class)));
		$manager = self::createStub(WorldManager::class);
		$manager->method("findEntity")->willReturnCallback(fn() => $this->damager);
		$server->method("getWorldManager")->willReturn($manager);
		$world = self::createStub(World::class);
		$world->method("getServer")->willReturn($server);
		$world->method("getBlockAt")->willReturn(VanillaBlocks::AIR());
		$world->method("isLoaded")->willReturn(true);
		$world->method("isGameRuleEnabled")->willReturnCallback(fn(GameRule $rule) => $this->gameRules[$rule->value] ?? $rule->getDefault());
		$this->world = $world;
	}

	public function testGameRulesControlPlayerDamage() : void{
		Timings::init();
		foreach([
			[GameRule::FALL_DAMAGE, EntityDamageEvent::CAUSE_FALL],
			[GameRule::DROWNING_DAMAGE, EntityDamageEvent::CAUSE_DROWNING],
			[GameRule::FREEZE_DAMAGE, EntityDamageEvent::CAUSE_FREEZING],
			[GameRule::FIRE_DAMAGE, EntityDamageEvent::CAUSE_FIRE],
			[GameRule::FIRE_DAMAGE, EntityDamageEvent::CAUSE_FIRE_TICK],
			[GameRule::FIRE_DAMAGE, EntityDamageEvent::CAUSE_LAVA]
		] as [$rule, $cause]){
			foreach([true, false] as $enabled){
				$this->gameRules = [$rule->value => $enabled];
				$player = CombatDamagePlayer::create($this->world);
				$health = $player->getHealth();
				$event = new EntityDamageEvent($player, $cause, 1);
				$player->attack($event);
				self::assertSame(!$enabled, $event->isCancelled(), $rule->value);
				self::assertSame($health - ($enabled ? 1 : 0), $player->getHealth(), $rule->value);
			}
		}
	}

	public function testNaturalRegenerationRule() : void{
		foreach([true, false] as $enabled){
			$this->gameRules = [GameRule::NATURAL_REGENERATION->value => $enabled];
			$player = CombatDamagePlayer::create($this->world);
			$player->setHealth(10);
			$player->getHungerManager()->tick(80);
			self::assertSame($enabled ? 12.0 : 10.0, $player->getHealth(), "One from peaceful difficulty, one from being fed");
		}
	}

	public function testMobLootRule() : void{
		$experience = [];
		$this->world->method("dropExperience")->willReturnCallback(function(Vector3 $pos, int $amount) use (&$experience) : array{
			$experience[] = $amount;
			return [];
		});
		foreach([true, false] as $enabled){
			$this->gameRules = [GameRule::DO_MOB_LOOT->value => $enabled];
			CombatDamageTarget::create($this->world)->kill();
		}
		self::assertCount(2, $experience);
		self::assertGreaterThan(0, $experience[0]);
		self::assertSame(0, $experience[1]);
	}

	public function testKeepInventoryRule() : void{
		foreach([true, false] as $enabled){
			$this->gameRules = [GameRule::KEEP_INVENTORY->value => $enabled];
			$player = CombatDamagePlayer::create($this->world);
			$player->prepareForDeath();
			$player->getXpManager()->setXpLevel(5);
			$player->kill();
			self::assertSame(!$enabled, $player->getInventory()->getItemInHand()->isNull());
			self::assertSame($enabled ? 5 : 0, $player->getXpManager()->getXpLevel());
		}
	}

	public function testAttackerEffectsApplyOnlyToMelee() : void{
		$target = CombatDamageTarget::create($this->world);
		foreach([
			"strength I" => [1, false, 11.4],
			"strength II" => [2, false, 15.82],
			"weakness I" => [0, true, 5.9],
			"strength II and weakness I" => [2, true, 12.156],
		] as $case => [$strength, $weakness, $expected]){
			$player = CombatDamagePlayer::create($this->world);
			if($strength > 0){
				$player->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: $strength - 1));
			}
			if($weakness){
				$player->getEffects()->add(new EffectInstance(VanillaEffects::WEAKNESS()));
			}

			$melee = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
			self::assertEqualsWithDelta($expected, $melee->getFinalDamage(), self::DELTA, $case);
			foreach([EntityDamageEvent::CAUSE_PROJECTILE, EntityDamageEvent::CAUSE_MAGIC] as $cause){
				$event = new EntityDamageByEntityEvent($player, $target, $cause, 8);
				self::assertSame(8.0, $event->getFinalDamage(), $case);
			}
		}
	}

	public function testSharpnessAndStrengthAreIncludedInCritical() : void{
		foreach(Hand::cases() as $hand){
			$player = CombatDamagePlayer::create($this->world);
			$sword = VanillaItems::DIAMOND_SWORD();
			$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 5));
			$hand->getInventory($player)->setItemInHand($sword);
			$player->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: 1));

			foreach([[false, 25.96], [true, 38.94]] as [$falling, $damage]){
				$player->setFalling($falling);
				$target = CombatDamageTarget::create($this->world);
				self::assertTrue($player->withInteractionHand($hand, fn() => $player->attackEntity($target)));
				self::assertEqualsWithDelta($damage, 100 - $target->getHealth(), self::DELTA);
				$event = $target->getLastDamageCause();
				self::assertInstanceOf(EntityDamageByEntityEvent::class, $event);
				self::assertSame($hand, $event->getHand());
			}
		}
	}

	public function testSmiteAndBaneUseTheTargetFamilyAndBedrockRounding() : void{
		$player = CombatDamagePlayer::create($this->world);
		foreach([1 => 2, 2 => 5, 3 => 7, 4 => 10, 5 => 12] as $level => $bonus){
			foreach([VanillaEnchantments::SMITE(), VanillaEnchantments::BANE_OF_ARTHROPODS()] as $enchantment){
				$sword = VanillaItems::DIAMOND_SWORD();
				$sword->addEnchantment(new EnchantmentInstance($enchantment, $level));
				$player->getInventory()->setItemInHand($sword);
				foreach([CombatDamageTarget::create($this->world), CombatSpiderTarget::create($this->world)] as $target){
					$spider = $target instanceof CombatSpiderTarget;
					$matches = $spider === ($enchantment === VanillaEnchantments::BANE_OF_ARTHROPODS());
					self::assertTrue($player->attackEntity($target));
					self::assertSame((float) (92 - ($matches ? $bonus : 0)), $target->getHealth());
					$slow = $target->getEffects()->get(VanillaEffects::SLOWNESS());
					if($spider && $matches){
						self::assertNotNull($slow);
						self::assertSame(4, $slow->getEffectLevel());
						self::assertGreaterThanOrEqual(20, $slow->getDuration());
						self::assertLessThanOrEqual(20 + 10 * $level, $slow->getDuration());
					}else{
						self::assertNull($slow);
					}
				}
			}
		}
	}

	public function testLootingUsesTheMainHandAtDeathAndExpires() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$target->attack(new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_PROJECTILE, 5));
		self::assertSame(0, $target->getLootingLevel());
		$sword = VanillaItems::DIAMOND_SWORD();
		$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOOTING(), 3));
		$player->getInventory()->setItemInHand($sword);
		$target->setLastDamageCause(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_FIRE_TICK, 1));
		self::assertSame(3, $target->getLootingLevel());
		self::assertSame($player, $target->getLastAttackingPlayer());
		$drops = $target->getDrops();
		self::assertSame(ItemTypeIds::ROTTEN_FLESH, $drops[0]->getTypeId());
		self::assertGreaterThanOrEqual(3, $drops[0]->getCount());
		self::assertLessThanOrEqual(5, $drops[0]->getCount());
		$target->ticksLived += 101;
		self::assertNull($target->getLastAttackingPlayer());
		self::assertSame(0, $target->getLootingLevel());
		foreach($target->getDrops() as $drop){
			self::assertSame(ItemTypeIds::ROTTEN_FLESH, $drop->getTypeId());
			self::assertLessThanOrEqual(2, $drop->getCount());
		}
	}

	public function testLootingUsesTheAttackingHandForDelayedKills() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$sword = VanillaItems::DIAMOND_SWORD();
		$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::LOOTING(), 2));
		$player->getOffHandInventory()->setItemInHand($sword);
		self::assertTrue($player->withInteractionHand(Hand::OFFHAND, fn() => $player->attackEntity($target)));
		$target->setLastDamageCause(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_FIRE_TICK, 1));
		self::assertSame(2, $target->getLootingLevel());
		$player->getOffHandInventory()->clear(0);
		self::assertSame(0, $target->getLootingLevel());
	}

	public function testCancelledHitsDoNotCreditLooting() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$event = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5);
		$event->cancel();
		$target->attack($event);
		self::assertNull($target->getLastAttackingPlayer());
	}

	public function testSoulSpeedOnlyTriggersOnNewSoulBlocksOnTheGround() : void{
		$world = $this->createMock(World::class);
		$world->method("isLoaded")->willReturn(true);
		$world->expects(self::exactly(3))->method("getBlock")->willReturn(VanillaBlocks::STONE(), VanillaBlocks::SOUL_SAND(), VanillaBlocks::SOUL_SOIL());
		$world->expects(self::exactly(2))->method("addParticle")->with(self::anything(), self::isInstanceOf(SoulParticle::class));
		$target = CombatDamageTarget::create($world);
		$boots = VanillaItems::DIAMOND_BOOTS();
		$boots->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SOUL_SPEED(), 3));
		$target->getArmorInventory()->setBoots($boots);
		$target->stepFrom(1);
		$target->onGround = true;
		$target->stepFrom(0.5);
		$target->stepFrom(-1);
		$target->stepFrom(1);
		$target->stepFrom(-1);
	}

	public function testImpalingAndDepthStriderWorkInShallowWater() : void{
		$player = CombatDamagePlayer::create($this->world);
		$trident = VanillaItems::TRIDENT();
		$trident->addEnchantment(new EnchantmentInstance(VanillaEnchantments::IMPALING(), 3));
		$player->getInventory()->setItemInHand($trident);
		$water = VanillaBlocks::WATER()->setDecay(5);
		$water->position($this->world, 0, 64, 0);
		foreach([0, 1, 2, 3] as $level){
			$target = CombatDamageTarget::create($this->world);
			$target->intersectingBlocks = [$water];
			self::assertTrue($target->isWet());
			self::assertTrue($player->attackEntity($target));
			self::assertSame(84.0, $target->getHealth());
			$boots = VanillaItems::IRON_BOOTS();
			$boots->addEnchantment(new EnchantmentInstance(VanillaEnchantments::DEPTH_STRIDER(), $level));
			$target->getArmorInventory()->setBoots($boots);
			$flow = $target->moveWithCurrent();
			self::assertEqualsWithDelta(1 - $level / 3, $flow->x, self::DELTA);
			self::assertEqualsWithDelta(1.0, $flow->y, self::DELTA);
		}
	}

	public function testMaceSmashAndWindBurstAreConditionalOnASuccessfulHit() : void{
		$player = CombatDamagePlayer::create($this->world);
		$mace = VanillaItems::MACE();
		self::assertSame(0.0, $mace->getSmashDamage(1.5));
		self::assertSame(12.0, $mace->getSmashDamage(3));
		self::assertSame(22.0, $mace->getSmashDamage(8));
		self::assertSame(24.0, $mace->getSmashDamage(10));
		$mace->addEnchantment(new EnchantmentInstance(VanillaEnchantments::DENSITY(), 2));
		$mace->addEnchantment(new EnchantmentInstance(VanillaEnchantments::WIND_BURST(), 2));
		$player->getInventory()->setItemInHand($mace);
		$player->setFalling(true);
		$player->setFallDistance(4);
		$target = CombatDamageTarget::create($this->world);
		$target->noDamageTicks = 1;
		self::assertFalse($player->attackEntity($target));
		self::assertSame(4.0, $player->getFallDistance());
		self::assertSame(-0.5, $player->getMotion()->y);
		$target->noDamageTicks = 0;
		self::assertTrue($player->attackEntity($target));
		self::assertSame(64.0, $target->getHealth()); // (6 + 14 + 4) * 1.5
		self::assertSame(0.0, $player->getFallDistance());
		self::assertEqualsWithDelta(1.85, $player->getMotion()->y, self::DELTA);
	}

	public function testBreachOnlyReducesArmorMitigation() : void{
		$player = CombatDamagePlayer::create($this->world);
		foreach([1 => 3.3768, 4 => 5.04] as $level => $expected){
			$mace = VanillaItems::MACE();
			$mace->addEnchantment(new EnchantmentInstance(VanillaEnchantments::BREACH(), $level));
			$player->getInventory()->setItemInHand($mace);
			$armor = new Armor(new ItemIdentifier(ItemTypeIds::DIAMOND_CHESTPLATE), "Test Armor", new ArmorTypeInfo(15, 100, ArmorInventory::SLOT_CHEST));
			$armor->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROTECTION(), 4));
			$target = CombatDamageTarget::create($this->world);
			$target->getArmorInventory()->setChestplate($armor);
			self::assertTrue($player->attackEntity($target));
			self::assertEqualsWithDelta($expected, 100 - $target->getHealth(), self::DELTA);
		}
	}

	public function testCriticalConditionsWhileDescending() : void{
		foreach([
			"sprinting" => [true, false, null, 12.0],
			"grounded" => [false, true, null, 8.0],
			"slow falling" => [false, false, VanillaEffects::SLOW_FALLING(), 8.0],
			"blindness" => [false, false, VanillaEffects::BLINDNESS(), 8.0],
			"levitation while descending" => [false, false, VanillaEffects::LEVITATION(), 12.0],
		] as $case => [$sprinting, $onGround, $effect, $expected]){
			$player = CombatDamagePlayer::create($this->world);
			$player->setFalling(true);
			$player->setSprinting($sprinting);
			$player->onGround = $onGround;
			if($effect !== null){
				$player->getEffects()->add(new EffectInstance($effect));
			}

			$target = CombatDamageTarget::create($this->world);
			self::assertTrue($player->attackEntity($target), $case);
			self::assertEqualsWithDelta($expected, 100 - $target->getHealth(), self::DELTA, $case);
		}
	}

	public function testCriticalRequiresAnUnobstructedDescent() : void{
		$player = CombatDamagePlayer::create($this->world);
		$player->setFalling(true);
		foreach([VanillaBlocks::WATER(), VanillaBlocks::LADDER(), VanillaBlocks::COBWEB()] as $block){
			$block->position($this->world, 0, 64, 0);
			$player->intersectingBlocks = [$block];
			$target = CombatDamageTarget::create($this->world);
			self::assertTrue($player->attackEntity($target));
			self::assertSame(92.0, $target->getHealth(), $block->getName());
		}

		$player->intersectingBlocks = [];
		$player->getEffects()->add(new EffectInstance(VanillaEffects::LEVITATION()));
		$player->moveUpwards();
		self::assertGreaterThan(0.0, $player->getFallDistance());
		$target = CombatDamageTarget::create($this->world);
		self::assertTrue($player->attackEntity($target));
		self::assertSame(92.0, $target->getHealth());
	}

	public function testCriticalAtWaterBoundary() : void{
		$player = CombatDamagePlayer::create($this->world);
		foreach([0, 7] as $decay){
			$water = VanillaBlocks::WATER()->setDecay($decay);
			$water->position($this->world, 0, 64, 0);
			$player->intersectingBlocks = [$water];
			foreach([[64.59799194335938, 8.0], [64.5989990234375, 12.0], [64.8, 12.0]] as [$y, $damage]){
				$player->setFalling(true, $y);
				$target = CombatDamageTarget::create($this->world);
				self::assertTrue($player->attackEntity($target));
				self::assertSame($damage, 100 - $target->getHealth());
			}
		}
	}

	public function testSlowFallingOnlySlowsDescentAndClearsFallDistance() : void{
		$target = CombatDamageTarget::create($this->world);
		$target->setFallDistance(10);
		$target->getEffects()->add(new EffectInstance(VanillaEffects::SLOW_FALLING()));
		self::assertEqualsWithDelta(-0.0098, $target->moveVertically(0), self::DELTA);
		self::assertSame(0.0, $target->getFallDistance());
		self::assertEqualsWithDelta(0.3332, $target->moveVertically(0.42), self::DELTA);
		$target->getEffects()->remove(VanillaEffects::SLOW_FALLING());
		self::assertEqualsWithDelta(-0.0784, $target->moveVertically(0), self::DELTA);
		self::assertEqualsWithDelta(0.0784, $target->getFallDistance(), self::DELTA);
	}

	public function testSlowFallingPreservesTimeInAir() : void{
		$player = CombatDamagePlayer::create($this->world);
		$player->getEffects()->add(new EffectInstance(VanillaEffects::SLOW_FALLING()));
		$player->setFalling(true);
		$player->descendAfterTicks(12);
		self::assertSame(0.0, $player->getFallDistance());
		self::assertSame(12, $player->getInAirTicks());
	}

	public function testArmorUsesToughnessAndCapsEffectiveDefense() : void{
		$player = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$armor = $target->getArmorInventory();
		$diamond = [VanillaItems::DIAMOND_HELMET(), VanillaItems::DIAMOND_CHESTPLATE(), VanillaItems::DIAMOND_LEGGINGS(), VanillaItems::DIAMOND_BOOTS()];
		$netherite = [VanillaItems::NETHERITE_HELMET(), VanillaItems::NETHERITE_CHESTPLATE(), VanillaItems::NETHERITE_LEGGINGS(), VanillaItems::NETHERITE_BOOTS()];
		foreach(["diamond" => [$diamond, 2.24], "netherite" => [$netherite, 2.112]] as $material => [$pieces, $expected]){
			$armor->setContents($pieces);
			$event = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
			$target->applyDamageModifiers($event);
			self::assertEqualsWithDelta($expected, $event->getFinalDamage(), self::DELTA, $material);
		}

		// Bedrock 1.26.70.3, custom chestplates without toughness. Strong hit = Sharpness V + Strength II.
		foreach([
			20 => [2.88, 18.670432],
			24 => [1.6, 14.516832],
			25 => [1.6, 13.478432],
			26 => [1.6, 12.440032],
			30 => [1.6, 8.286432],
			40 => [1.6, 5.192]
		] as $points => [$weak, $strong]){
			$chestplate = new Armor(new ItemIdentifier(ItemTypeIds::DIAMOND_CHESTPLATE), "Test Armor", new ArmorTypeInfo($points, 100, ArmorInventory::SLOT_CHEST));
			$armor->setContents([ArmorInventory::SLOT_CHEST => $chestplate]);
			foreach([[8, $weak], [25.96, $strong]] as [$raw, $expected]){
				$event = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $raw);
				$target->applyDamageModifiers($event);
				self::assertEqualsWithDelta($expected, $event->getFinalDamage(), self::DELTA, "armor points $points, damage $raw");
			}
		}

		foreach($diamond as $piece){
			$piece->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROTECTION(), 4));
		}
		$armor->setContents($diamond);
		$event = new EntityDamageByEntityEvent($player, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		$target->applyDamageModifiers($event);
		self::assertEqualsWithDelta(0.8064, $event->getFinalDamage(), self::DELTA);

		foreach($diamond as $piece){
			$piece->removeEnchantments();
			$piece->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROJECTILE_PROTECTION(), 4));
		}
		$armor->setContents($diamond);
		$projectile = new EntityDamageEvent($target, EntityDamageEvent::CAUSE_PROJECTILE, 8);
		$target->applyDamageModifiers($projectile);
		self::assertEqualsWithDelta(0.448, $projectile->getFinalDamage(), self::DELTA);
	}

	public function testCooldownSubtractsThePreviousMitigatedHit() : void{
		$player = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$target->getArmorInventory()->setContents([
			VanillaItems::DIAMOND_HELMET(), VanillaItems::DIAMOND_CHESTPLATE(), VanillaItems::DIAMOND_LEGGINGS(), VanillaItems::DIAMOND_BOOTS()
		]);
		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(2.24, 100 - $target->getHealth(), self::DELTA);
		$player->setFalling(true);
		self::assertTrue($player->attackEntity($target));
		$event = $target->getLastDamageCause();
		self::assertNotNull($event);
		self::assertEqualsWithDelta(-2.24, $event->getModifier(EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN), self::DELTA);
		self::assertEqualsWithDelta(1.6, $event->getFinalDamage(), self::DELTA);
	}

	public function testSpecialisedProtectionAndDamageCauses() : void{
		$target = CombatDamageTarget::create($this->world);
		foreach([
			[VanillaEnchantments::FEATHER_FALLING(), EntityDamageEvent::CAUSE_FALL, 5.2],
			[VanillaEnchantments::PROTECTION(), EntityDamageEvent::CAUSE_FALL, 8.4],
			[VanillaEnchantments::FIRE_PROTECTION(), EntityDamageEvent::CAUSE_FIRE_TICK, 6.8],
			[VanillaEnchantments::BLAST_PROTECTION(), EntityDamageEvent::CAUSE_ENTITY_EXPLOSION, 6.6368],
			[VanillaEnchantments::PROJECTILE_PROTECTION(), EntityDamageEvent::CAUSE_PROJECTILE, 6.6368],
			[VanillaEnchantments::PROJECTILE_PROTECTION(), EntityDamageEvent::CAUSE_ENTITY_ATTACK, 9.76]
		] as [$enchantment, $cause, $expected]){
			$boots = VanillaItems::DIAMOND_BOOTS();
			$boots->addEnchantment(new EnchantmentInstance($enchantment, 4));
			$target->getArmorInventory()->setBoots($boots);
			$event = new EntityDamageEvent($target, $cause, 10);
			$target->applyDamageModifiers($event);
			self::assertEqualsWithDelta($expected, $event->getFinalDamage(), self::DELTA);
		}

		$boots = VanillaItems::DIAMOND_BOOTS();
		$boots->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROTECTION(), 4));
		$target->getArmorInventory()->setBoots($boots);
		$target->getEffects()->add(new EffectInstance(VanillaEffects::RESISTANCE(), amplifier: 3));
		foreach([EntityDamageEvent::CAUSE_VOID, EntityDamageEvent::CAUSE_STARVATION, EntityDamageEvent::CAUSE_SUICIDE] as $cause){
			$event = new EntityDamageEvent($target, $cause, 1);
			$target->applyDamageModifiers($event);
			self::assertSame(1.0, $event->getFinalDamage());
		}
	}

	public function testResistanceAndAbsorption() : void{
		$player = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$target->getEffects()->add(new EffectInstance(VanillaEffects::RESISTANCE()));
		$target->setAbsorption(4);

		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(2.4, 100 - $target->getHealth(), self::DELTA);
		self::assertSame(0.0, $target->getAbsorption());
		self::assertFalse($player->attackEntity($target));
		$player->setFalling(true);
		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(5.6, 100 - $target->getHealth(), self::DELTA);
	}

	public function testTotemActivatesOnlyAfterAbsorptionAndDoesNotLowerCooldownThreshold() : void{
		$target = CombatDamagePlayer::create($this->world);
		$target->getOffHandInventory()->setItem(0, VanillaItems::TOTEM());
		$target->setAbsorption(4);
		$target->attack(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 20));
		self::assertSame(4.0, $target->getHealth());
		self::assertFalse($target->getOffHandInventory()->getItem(0)->isNull());
		$target->attack(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 27));
		self::assertSame(1.0, $target->getHealth());
		self::assertTrue($target->getOffHandInventory()->getItem(0)->isNull());
		self::assertSame(8.0, $target->getAbsorption());
		self::assertSame(900, $target->getEffects()->get(VanillaEffects::REGENERATION())?->getDuration());
		self::assertSame(0, $target->getEffects()->get(VanillaEffects::FIRE_RESISTANCE())?->getAmplifier());
		self::assertSame(800, $target->getEffects()->get(VanillaEffects::FIRE_RESISTANCE())?->getDuration());

		$third = new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 26);
		$target->attack($third);
		self::assertTrue($third->isCancelled());
		self::assertSame(8.0, $target->getAbsorption());
	}

	public function testTotemRestoresOneHealthFromFractionalHealth() : void{
		$target = CombatDamagePlayer::create($this->world);
		$target->setHealth(0.5);
		$target->getOffHandInventory()->setItem(0, VanillaItems::TOTEM());
		$target->attack(new EntityDamageEvent($target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8));
		self::assertSame(1.0, $target->getHealth());
		self::assertTrue($target->getOffHandInventory()->getItem(0)->isNull());
	}

	public function testArmorWearUsesTheFullAttackEvenDuringCooldown() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		$armor = $target->getArmorInventory();
		$armor->setChestplate(VanillaItems::DIAMOND_CHESTPLATE());
		$sword = VanillaItems::DIAMOND_SWORD();
		$sword->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), 5));
		$player->getInventory()->setItemInHand($sword);
		$player->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: 1));

		foreach([[false, true, 6], [false, false, 6], [true, true, 15]] as [$falling, $accepted, $wear]){
			$player->setFalling($falling);
			self::assertSame($accepted, $player->attackEntity($target));
			$piece = $armor->getChestplate();
			self::assertInstanceOf(Armor::class, $piece);
			self::assertSame($wear, $piece->getDamage());
			self::assertSame(1, $target->knockbacks);
		}
	}

	public function testExtremeDamageBreaksArmorWithUnbreaking() : void{
		$target = CombatDamageTarget::create($this->world);
		$piece = VanillaItems::DIAMOND_CHESTPLATE();
		$piece->addEnchantment(new EnchantmentInstance(VanillaEnchantments::UNBREAKING(), 3));
		$target->getArmorInventory()->setChestplate($piece);
		$target->damageArmor(1e30);
		self::assertTrue($target->getArmorInventory()->getChestplate()->isNull());
	}

	public function testExtremeStrengthDoesNotBypassTotemOrResistance() : void{
		$attacker = CombatDamagePlayer::create($this->world);
		$attacker->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: 255));
		$target = CombatDamagePlayer::create($this->world);
		$target->setHealth(7);
		$target->getOffHandInventory()->setItem(0, VanillaItems::TOTEM());
		$hit = new EntityDamageByEntityEvent($attacker, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		$target->applyDamageModifiers($hit);
		self::assertSame(6.0, $hit->getFinalDamage());
		$hit->setModifier(0, EntityDamageEvent::MODIFIER_TOTEM);
		self::assertGreaterThan(1.0e30, $hit->getFinalDamage());

		$target->attack(new EntityDamageByEntityEvent($attacker, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8));
		self::assertSame(1.0, $target->getHealth());
		self::assertTrue($target->getOffHandInventory()->getItem(0)->isNull());

		$resistant = CombatDamageTarget::create($this->world);
		$resistant->getEffects()->add(new EffectInstance(VanillaEffects::RESISTANCE(), amplifier: 4));
		$hit = new EntityDamageByEntityEvent($attacker, $resistant, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		$resistant->applyDamageModifiers($hit);
		self::assertSame(0.0, $hit->getFinalDamage());
	}

	public function testExtremeStrengthAndWeaknessRetainTheReducedDamage() : void{
		$attacker = CombatDamagePlayer::create($this->world);
		$attacker->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH(), amplifier: 255));
		$attacker->getEffects()->add(new EffectInstance(VanillaEffects::WEAKNESS(), amplifier: 255));
		$target = CombatDamageTarget::create($this->world);
		$hit = new EntityDamageByEntityEvent($attacker, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 8);
		self::assertEqualsWithDelta(259949.1167318769, $hit->getFinalDamage(), self::DELTA);
		$hit->setModifier(0, EntityDamageEvent::MODIFIER_WEAKNESS);
		self::assertGreaterThan(1.0e30, $hit->getFinalDamage());
	}

	public function testFullyWeakenedAttackHasNoHitEffects() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$player->getEffects()->add(new EffectInstance(VanillaEffects::WEAKNESS(), amplifier: 9));
		$target = CombatDamageTarget::create($this->world);
		$armor = $target->getArmorInventory();
		$piece = VanillaItems::DIAMOND_CHESTPLATE();
		$armor->setChestplate($piece);
		self::assertFalse($player->attackEntity($target));
		self::assertSame(0, $target->knockbacks);
		self::assertNull($target->getLastDamageCause());
		self::assertTrue($piece->equalsExact($armor->getChestplate()));
	}

	public function testPluginCanInspectModifyAndCancelAMeleeHit() : void{
		$player = $this->damager = CombatDamagePlayer::create($this->world);
		$player->getEffects()->add(new EffectInstance(VanillaEffects::STRENGTH()));
		$target = CombatDamageTarget::create($this->world);
		$piece = VanillaItems::DIAMOND_CHESTPLATE();
		$target->getArmorInventory()->setChestplate($piece);
		$target->setAbsorption(2);
		$handler = static function(EntityDamageByEntityEvent $event) : void{
			self::assertSame(8.0, $event->getBaseDamage());
			self::assertEqualsWithDelta(3.4, $event->getModifier(EntityDamageEvent::MODIFIER_STRENGTH), self::DELTA);
			self::assertLessThan(0, $event->getModifier(EntityDamageEvent::MODIFIER_ARMOR));
			if(!$event->isApplicable(EntityDamageEvent::MODIFIER_CRITICAL)){
				$event->cancel();
			}else{
				self::assertEqualsWithDelta(5.7, $event->getModifier(EntityDamageEvent::MODIFIER_CRITICAL), self::DELTA);
				$event->setBaseDamage(9);
				$event->setModifier(0, EntityDamageEvent::MODIFIER_ARMOR);
			}
		};
		$list = HandlerListManager::global()->getListFor(EntityDamageByEntityEvent::class);
		$listener = new RegisteredListener($handler, EventPriority::NORMAL, self::createStub(Plugin::class), false, new TimingsHandler("combat test"));
		$list->register($listener);
		try{
			self::assertFalse($player->attackEntity($target));
			self::assertSame(100.0, $target->getHealth());
			self::assertSame(2.0, $target->getAbsorption());
			self::assertSame(0, $target->knockbacks);
			self::assertTrue($piece->equalsExact($target->getArmorInventory()->getChestplate()));
			$player->setFalling(true);
			self::assertTrue($player->attackEntity($target));
			self::assertEqualsWithDelta(16.1, 100 - $target->getHealth(), self::DELTA);
			self::assertSame(1, $target->knockbacks);
		}finally{
			$list->unregister($listener);
		}
	}

	public function testCooldownUsesTheStrongestHitEvenWithIdenticalBaseDamage() : void{
		Timings::init();
		$player = CombatDamagePlayer::create($this->world);
		$target = CombatDamageTarget::create($this->world);
		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(92.0, $target->getHealth(), self::DELTA);

		$target->advanceTicks(4);
		$player->setFalling(true);
		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(88.0, $target->getHealth(), self::DELTA);

		$target->advanceTicks(6);
		self::assertFalse($player->attackEntity($target));
		self::assertEqualsWithDelta(88.0, $target->getHealth(), self::DELTA);

		$target->advanceTicks(4);
		$player->setFalling(false);
		self::assertTrue($player->attackEntity($target));
		self::assertEqualsWithDelta(80.0, $target->getHealth(), self::DELTA);
	}
}

// Exercise the real combat methods without starting a server, a network session or a world tick loop.
trait CombatDamageFixture{
	/** @var list<Block> */
	public array $intersectingBlocks = [];

	public static function create(World $world) : self{
		$entity = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$entity->server = $world->getServer();
		$entity->location = new Location(0, 64, 0, $world, 0, 0);
		$entity->size = $entity->getInitialSizeInfo();
		$entity->boundingBox = new AxisAlignedBB(-0.3, 64, -0.3, 0.3, 65.8, 0.3);
		$entity->effectManager = new EffectManager($entity);
		$entity->armorInventory = new ArmorInventory($entity);
		$entity->attributeMap = new AttributeMap();
		$entity->addAttributes();
		$entity->initCombatFixture();
		return $entity;
	}

	/** @return list<Block> */
	protected function getBlocksAroundWithEntityInsideActions() : array{
		return $this->intersectingBlocks;
	}

	public function broadcastAnimation(Animation $animation, ?array $targets = null) : void{}

	public function broadcastSound(Sound $sound, ?array $targets = null) : void{}

	public function __destruct(){}
}

final class CombatDamagePlayer extends Player{
	use CombatDamageFixture;

	protected function initCombatFixture() : void{
		$this->id = 1;
		$this->gamemode = GameMode::SURVIVAL;
		$this->inventory = new PlayerInventory($this);
		$this->offHandInventory = new PlayerOffHandInventory($this);
		$this->inventory->setItemInHand(VanillaItems::DIAMOND_SWORD());
		$this->hungerManager = new HungerManager($this);
		$this->setFalling(false);
	}

	public function prepareForDeath() : void{
		$this->xpManager = new ExperienceManager($this);
		$this->displayName = "Test";
		$this->craftingGrid = new PlayerCraftingInventory($this);
		$this->cursorInventory = new PlayerCursorInventory($this);
		$this->networkSession = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
	}

	public function setFalling(bool $falling, float $y = 64) : void{
		$this->location->y = $y;
		$this->onGround = !$falling;
		$this->motion = new Vector3(0, $falling ? -0.5 : 0, 0);
		$this->setFallDistance($falling ? 1 : 0);
	}

	public function setMotion(Vector3 $motion) : bool{
		$this->motion = $motion;
		return true;
	}

	public function moveUpwards() : void{
		$this->updateFallState(0.25, false);
	}

	public function descendAfterTicks(int $ticks) : void{
		$this->inAirTicks = $ticks;
		$this->updateFallState(-0.1, false);
	}
}

class CombatDamageTarget extends Zombie{
	use CombatDamageFixture;

	public int $knockbacks = 0;

	protected function initCombatFixture() : void{
		$this->id = 2;
		$this->gravity = $this->getInitialGravity();
		$this->drag = $this->getInitialDragMultiplier();
		(new \ReflectionProperty(Entity::class, "networkProperties"))->setValue($this, new EntityMetadataCollection());
		$this->setMaxHealth(100);
		$this->setHealth(100);
	}

	public function knockBack(float $x, float $z, float $force = self::DEFAULT_KNOCKBACK_FORCE, ?float $verticalLimit = self::DEFAULT_KNOCKBACK_VERTICAL_LIMIT) : void{
		++$this->knockbacks;
	}

	// Force the top of the loot range so the test cannot pass on the unenchanted base drop.
	protected function getLootingBonus(int $level) : int{
		return $level;
	}

	public function stepFrom(float $x) : void{
		$this->onSoulSpeedStep($x, 0);
	}

	public function moveWithCurrent() : Vector3{
		$this->motion = Vector3::zero();
		$this->applyCurrent(new Vector3(1, 1, 0));
		return $this->motion;
	}

	public function moveVertically(float $velocity) : float{
		$this->motion = new Vector3(0, $velocity, 0);
		$this->tryChangeMovement();
		$this->updateFallState($this->motion->y, false);
		return $this->motion->y;
	}

	public function advanceTicks(int $ticks) : void{
		$this->entityBaseTick($ticks);
	}
}

final class CombatSpiderTarget extends CombatDamageTarget{
	use CombatDamageFixture;

	public static function getNetworkTypeId() : string{ return EntityIds::SPIDER; }
}
