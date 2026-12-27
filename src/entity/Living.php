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

use pocketmine\block\Block;
use pocketmine\block\BlockTypeIds;
use pocketmine\block\SculkCatalyst;
use pocketmine\block\TrialSpawner;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\Water;
use pocketmine\data\bedrock\EffectIdMap;
use pocketmine\entity\animation\DeathAnimation;
use pocketmine\entity\animation\HurtAnimation;
use pocketmine\entity\animation\RespawnAnimation;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\EffectManager;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\projectile\Projectile;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityDeathEvent;
use pocketmine\event\entity\EntityFrostWalkerEvent;
use pocketmine\inventory\ArmorInventory;
use pocketmine\inventory\CallbackInventoryListener;
use pocketmine\inventory\Hand;
use pocketmine\inventory\Inventory;
use pocketmine\item\Armor;
use pocketmine\item\Durable;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\math\VoxelRayTrace;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\network\mcpe\EntityEventBroadcaster;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use pocketmine\timings\Timings;
use pocketmine\utils\Binary;
use pocketmine\utils\Limits;
use pocketmine\utils\Utils;
use pocketmine\world\GameRule;
use pocketmine\world\particle\SoulParticle;
use pocketmine\world\sound\BurpSound;
use pocketmine\world\sound\EntityLandSound;
use pocketmine\world\sound\EntityLongFallSound;
use pocketmine\world\sound\EntityShortFallSound;
use pocketmine\world\sound\ItemBreakSound;
use function abs;
use function array_shift;
use function atan2;
use function ceil;
use function count;
use function floor;
use function ksort;
use function max;
use function min;
use function mt_getrandmax;
use function mt_rand;
use function round;
use function sqrt;
use const M_PI;
use const PHP_INT_MAX;
use const SORT_NUMERIC;

abstract class Living extends Entity{
	protected const DEFAULT_BREATH_TICKS = 300;

	/**
	 * The default knockback multiplier when an entity is hit by another entity.
	 * Larger values knock the entity back with increased velocity.
	 */
	public const DEFAULT_KNOCKBACK_FORCE = 0.4;
	/**
	 * Limit of an entity's vertical knockback velocity when hit by another entity. Without this limit, the entity
	 * may be knocked far up into the air with large knockback forces.
	 */
	public const DEFAULT_KNOCKBACK_VERTICAL_LIMIT = 0.4;

	private const TAG_LEGACY_HEALTH = "HealF"; //TAG_Float
	private const TAG_HEALTH = "Health"; //TAG_Float
	private const TAG_BREATH_TICKS = "Air"; //TAG_Short
	private const TAG_ACTIVE_EFFECTS = "ActiveEffects"; //TAG_List<TAG_Compound>
	private const TAG_EFFECT_ID = "Id"; //TAG_Byte
	private const TAG_EFFECT_DURATION = "Duration"; //TAG_Int
	private const TAG_EFFECT_AMPLIFIER = "Amplifier"; //TAG_Byte
	private const TAG_EFFECT_SHOW_PARTICLES = "ShowParticles"; //TAG_Byte
	private const TAG_EFFECT_AMBIENT = "Ambient"; //TAG_Byte

	protected int $attackTime = 0;

	public int $deadTicks = 0;
	protected int $maxDeadTicks = 25;

	protected float $jumpVelocity = 0.42;

	protected EffectManager $effectManager;

	protected ArmorInventory $armorInventory;

	protected bool $breathing = true;
	protected int $breathTicks = self::DEFAULT_BREATH_TICKS;
	protected int $maxBreathTicks = self::DEFAULT_BREATH_TICKS;

	protected Attribute $healthAttr;
	protected Attribute $absorptionAttr;
	protected Attribute $knockbackResistanceAttr;
	protected Attribute $moveSpeedAttr;
	private ?float $movementSpeedWhileImmobilized = null;

	protected bool $sprinting = false;
	protected bool $sneaking = false;
	protected bool $gliding = false;
	protected bool $swimming = false;

	private ?int $frostWalkerLevel = null;
	private ?int $soulSpeedLevel = null;

	/** @var \WeakReference<Player>|null */
	private ?\WeakReference $lastPlayerHit = null;
	private int $lastPlayerHitTick = 0;
	private Hand $lastPlayerHitHand = Hand::MAINHAND;

	protected function getInitialDragMultiplier() : float{ return 0.02; }

	protected function getInitialGravity() : float{ return 0.08; }

	protected function getEffectiveGravity() : float{
		$gravity = parent::getEffectiveGravity();
		if($this->motion->y <= 0 && $this->effectManager->has(VanillaEffects::SLOW_FALLING())){
			return min($gravity, 0.01);
		}
		return $gravity;
	}

	abstract public function getName() : string;

	/** Plugins may override the family of a custom mob independently of its appearance. */
	public function isUndead() : bool{
		return match(static::getNetworkTypeId()){
			EntityIds::BOGGED, EntityIds::CAMEL_HUSK, EntityIds::DROWNED, EntityIds::HUSK, EntityIds::PARCHED,
			EntityIds::PHANTOM, EntityIds::SKELETON, EntityIds::SKELETON_HORSE, EntityIds::STRAY, EntityIds::WITHER,
			EntityIds::WITHER_SKELETON, EntityIds::ZOGLIN, EntityIds::ZOMBIE, EntityIds::ZOMBIE_HORSE,
			EntityIds::ZOMBIE_NAUTILUS, EntityIds::ZOMBIE_PIGMAN, EntityIds::ZOMBIE_VILLAGER, EntityIds::ZOMBIE_VILLAGER_V2 => true,
			default => false
		};
	}

	public function isArthropod() : bool{
		return match(static::getNetworkTypeId()){
			EntityIds::BEE, EntityIds::CAVE_SPIDER, EntityIds::ENDERMITE, EntityIds::SILVERFISH, EntityIds::SPIDER => true,
			default => false
		};
	}

	public function canBeRenamed() : bool{
		return true;
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);

		$this->effectManager = new EffectManager($this);
		$this->effectManager->getEffectAddHooks()->add(function() : void{ $this->networkPropertiesDirty = true; });
		$this->effectManager->getEffectRemoveHooks()->add(function() : void{ $this->networkPropertiesDirty = true; });

		$this->armorInventory = new ArmorInventory($this);
		//TODO: load/save armor inventory contents
		$this->armorInventory->getListeners()->add(CallbackInventoryListener::onAnyChange(fn() => NetworkBroadcastUtils::broadcastEntityEvent(
			$this->getViewers(),
			fn(EntityEventBroadcaster $broadcaster, array $recipients) => $broadcaster->onMobArmorChange($recipients, $this)
		)));
		$this->armorInventory->getListeners()->add(new CallbackInventoryListener(
			onSlotChange: function(Inventory $inventory, int $slot) : void{
				if($slot === ArmorInventory::SLOT_FEET){
					$this->frostWalkerLevel = $this->soulSpeedLevel = null;
				}
			},
			onContentChange: function() : void{ $this->frostWalkerLevel = $this->soulSpeedLevel = null; }
		));

		$health = $this->getMaxHealth();

		if(($healFTag = $nbt->getTag(self::TAG_LEGACY_HEALTH)) instanceof FloatTag){
			$health = $healFTag->getValue();
		}elseif(($healthTag = $nbt->getTag(self::TAG_HEALTH)) instanceof ShortTag){
			$health = $healthTag->getValue(); //Older versions of PocketMine-MP incorrectly saved this as a short instead of a float
		}elseif($healthTag instanceof FloatTag){
			$health = $healthTag->getValue();
		}

		$this->setHealth($health);

		$this->setAirSupplyTicks($nbt->getShort(self::TAG_BREATH_TICKS, self::DEFAULT_BREATH_TICKS));

		$activeEffectsTag = $nbt->getListTag(self::TAG_ACTIVE_EFFECTS, CompoundTag::class);
		if($activeEffectsTag !== null){
			foreach($activeEffectsTag as $e){
				$effect = EffectIdMap::getInstance()->fromId($e->getByte(self::TAG_EFFECT_ID));
				if($effect === null){
					continue;
				}

				$duration = $e->getInt(self::TAG_EFFECT_DURATION);
				$this->effectManager->add(new EffectInstance(
					$effect,
					$duration === -1 ? Limits::INT32_MAX : $duration,
					Binary::unsignByte($e->getByte(self::TAG_EFFECT_AMPLIFIER)),
					$e->getByte(self::TAG_EFFECT_SHOW_PARTICLES, 1) !== 0,
					$e->getByte(self::TAG_EFFECT_AMBIENT, 0) !== 0,
					infinite: $duration === -1
				));
			}
		}
	}

	protected function addAttributes() : void{
		$this->attributeMap->add($this->healthAttr = AttributeFactory::getInstance()->mustGet(Attribute::HEALTH));
		$this->attributeMap->add(AttributeFactory::getInstance()->mustGet(Attribute::FOLLOW_RANGE));
		$this->attributeMap->add($this->knockbackResistanceAttr = AttributeFactory::getInstance()->mustGet(Attribute::KNOCKBACK_RESISTANCE));
		$this->attributeMap->add($this->moveSpeedAttr = AttributeFactory::getInstance()->mustGet(Attribute::MOVEMENT_SPEED));
		$this->attributeMap->add(AttributeFactory::getInstance()->mustGet(Attribute::ATTACK_DAMAGE));
		$this->attributeMap->add($this->absorptionAttr = AttributeFactory::getInstance()->mustGet(Attribute::ABSORPTION));
	}

	/**
	 * Returns the name used to describe this entity in chat and command outputs.
	 */
	public function getDisplayName() : string{
		return $this->nameTag !== "" ? $this->nameTag : $this->getName();
	}

	public function setHealth(float $amount) : void{
		$wasAlive = $this->isAlive();
		parent::setHealth($amount);
		$this->healthAttr->setValue(ceil($this->getHealth()), true);
		if($this->isAlive() && !$wasAlive){
			$this->broadcastAnimation(new RespawnAnimation($this));
		}
	}

	public function getMaxHealth() : int{
		return (int) $this->healthAttr->getMaxValue();
	}

	public function setMaxHealth(int $amount) : void{
		$this->healthAttr->setMaxValue($amount)->setDefaultValue($amount);
	}

	public function getAbsorption() : float{
		return $this->absorptionAttr->getValue();
	}

	public function setAbsorption(float $absorption) : void{
		$this->absorptionAttr->setValue($absorption);
	}

	public function getSneakOffset() : float{
		return 0.0;
	}

	public function isSneaking() : bool{
		return $this->sneaking;
	}

	public function setSneaking(bool $value = true) : void{
		$this->sneaking = $value;
		$this->networkPropertiesDirty = true;
		$this->recalculateSize();
	}

	public function isSprinting() : bool{
		return $this->sprinting;
	}

	public function setSprinting(bool $value = true) : void{
		if($value !== $this->isSprinting()){
			$this->sprinting = $value;
			$this->networkPropertiesDirty = true;
			$this->applyMovementSpeedModifier(1.3, !$value);
			$this->moveSpeedAttr->markSynchronized(false); //TODO: reevaluate this hack
		}
	}

	public function isGliding() : bool{
		return $this->gliding;
	}

	public function setGliding(bool $value = true) : void{
		$this->gliding = $value;
		$this->networkPropertiesDirty = true;
		$this->recalculateSize();
	}

	public function isSwimming() : bool{
		return $this->swimming;
	}

	public function setSwimming(bool $value = true) : void{
		$this->swimming = $value;
		$this->networkPropertiesDirty = true;
		$this->recalculateSize();
	}

	private function recalculateSize() : void{
		$size = $this->getInitialSizeInfo();
		if($this->isSwimming() || $this->isGliding()){
			$width = $size->getWidth();
			$this->setSize((new EntitySizeInfo($width, $width, $width * 0.9))->scale($this->getScale()));
		}elseif($this->isSneaking()){
			$this->setSize((new EntitySizeInfo($size->getHeight() - $this->getSneakOffset(), $size->getWidth(), $size->getEyeHeight() - $this->getSneakOffset()))->scale($this->getScale()));
		}else{
			$this->setSize($size->scale($this->getScale()));
		}
	}

	public function getMovementSpeed() : float{
		return $this->moveSpeedAttr->getValue();
	}

	public function setMovementSpeed(float $v, bool $fit = false) : void{
		$this->moveSpeedAttr->setValue($v, $fit);
		if($this->movementSpeedWhileImmobilized !== null){
			$this->movementSpeedWhileImmobilized = $this->moveSpeedAttr->getValue();
			$this->moveSpeedAttr->setValue(0);
		}
	}

	/**
	 * @internal
	 * Slowness VII and above clamp movement to zero. Keep tracking speed changes
	 * while immobilized so removing the effect restores the correct speed.
	 */
	public function applyMovementSpeedModifier(float $multiplier, bool $remove = false) : void{
		$speed = $this->movementSpeedWhileImmobilized ?? $this->getMovementSpeed();
		if($multiplier <= 0){
			if($remove){
				$this->movementSpeedWhileImmobilized = null;
				$this->setMovementSpeed($speed);
			}else{
				$this->movementSpeedWhileImmobilized = $speed;
				$this->moveSpeedAttr->setValue(0);
			}
		}else{
			$this->setMovementSpeed($remove ? $speed / $multiplier : $speed * $multiplier);
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setFloat(self::TAG_HEALTH, $this->getHealth());

		$nbt->setShort(self::TAG_BREATH_TICKS, $this->getAirSupplyTicks());

		if(count($this->effectManager->all()) > 0){
			$effects = [];
			foreach($this->effectManager->all() as $effect){
				$effects[] = CompoundTag::create()
					->setByte(self::TAG_EFFECT_ID, EffectIdMap::getInstance()->toId($effect->getType()))
					->setByte(self::TAG_EFFECT_AMPLIFIER, Binary::signByte($effect->getAmplifier()))
					->setInt(self::TAG_EFFECT_DURATION, $effect->isInfinite() ? -1 : $effect->getDuration())
					->setByte(self::TAG_EFFECT_AMBIENT, $effect->isAmbient() ? 1 : 0)
					->setByte(self::TAG_EFFECT_SHOW_PARTICLES, $effect->isVisible() ? 1 : 0);
			}

			$nbt->setTag(self::TAG_ACTIVE_EFFECTS, new ListTag($effects));
		}

		return $nbt;
	}

	public function getEffects() : EffectManager{
		return $this->effectManager;
	}

	/**
	 * Causes the mob to consume the given Consumable object, applying applicable effects, health bonuses, food bonuses,
	 * etc.
	 */
	public function consumeObject(Consumable $consumable) : bool{
		$this->applyConsumptionResults($consumable);
		return true;
	}

	/**
	 * Applies effects from consuming the object. This shouldn't do any can-consume checks (those are expected to be
	 * handled by the caller).
	 */
	protected function applyConsumptionResults(Consumable $consumable) : void{
		foreach($consumable->getAdditionalEffects() as $effect){
			$this->effectManager->add($effect);
		}
		if($consumable instanceof FoodSource){
			$this->broadcastSound(new BurpSound());
		}

		$consumable->onConsume($this);
	}

	/**
	 * Returns the initial upwards velocity of a jumping entity in blocks/tick, including additional velocity due to effects.
	 */
	public function getJumpVelocity() : float{
		return $this->jumpVelocity + ((($jumpBoost = $this->effectManager->get(VanillaEffects::JUMP_BOOST())) !== null ? $jumpBoost->getEffectLevel() : 0) / 10);
	}

	/**
	 * Called when the entity jumps from the ground. This method adds upwards velocity to the entity.
	 */
	public function jump() : void{
		if($this->onGround){
			$this->motion = $this->motion->withComponents(null, $this->getJumpVelocity(), null); //Y motion should already be 0 if we're jumping from the ground.
		}
	}

	protected function updateFallState(float $distanceThisTick, bool $onGround) : ?float{
		if($this->effectManager->has(VanillaEffects::SLOW_FALLING())){
			// Still let the landing block react, without accumulating distance or trampling farmland.
			$landed = $onGround && ($distanceThisTick < 0 || $this->fallDistance > 0);
			$this->fallDistance = 0.0;
			return $landed ? $this->onHitGround() : null;
		}
		return parent::updateFallState($distanceThisTick, $onGround);
	}

	protected function calculateFallDamage(float $fallDistance) : float{
		return ceil($fallDistance - 3 - (($jumpBoost = $this->effectManager->get(VanillaEffects::JUMP_BOOST())) !== null ? $jumpBoost->getEffectLevel() : 0));
	}

	protected function onHitGround() : ?float{
		$fallBlockPos = $this->location->floor();
		$fallBlock = $this->getWorld()->getBlock($fallBlockPos);
		if(count($fallBlock->getCollisionBoxes()) === 0){
			$fallBlockPos = $fallBlockPos->down();
			$fallBlock = $this->getWorld()->getBlock($fallBlockPos);
		}
		$newVerticalVelocity = $fallBlock->onEntityLand($this);

		$damage = $this->calculateFallDamage($this->fallDistance);
		if($damage > 0){
			$ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_FALL, $damage);
			$this->attack($ev);

			$this->broadcastSound($damage > 4 ?
				new EntityLongFallSound($this) :
				new EntityShortFallSound($this)
			);
		}elseif($fallBlock->getTypeId() !== BlockTypeIds::AIR){
			$this->broadcastSound(new EntityLandSound($this, $fallBlock));
		}
		return $newVerticalVelocity;
	}

	/**
	 * Returns how many armour points this mob has. Armour points provide a percentage reduction to damage.
	 * For mobs which can wear armour, this should return the sum total of the armour points provided by their
	 * equipment.
	 */
	public function getArmorPoints() : int{
		$total = 0;
		foreach($this->armorInventory->getContents() as $item){
			$total += $item->getDefensePoints();
		}

		return $total;
	}

	/**
	 * Returns the highest level of the specified enchantment on any armour piece that the entity is currently wearing.
	 */
	public function getHighestArmorEnchantmentLevel(Enchantment $enchantment) : int{
		$result = 0;
		foreach($this->armorInventory->getContents() as $item){
			$result = max($result, $item->getEnchantmentLevel($enchantment));
		}

		return $result;
	}

	public function getArmorInventory() : ArmorInventory{
		return $this->armorInventory;
	}

	public function setOnFire(int $seconds) : void{
		parent::setOnFire($seconds - (int) min($seconds, $seconds * $this->getHighestArmorEnchantmentLevel(VanillaEnchantments::FIRE_PROTECTION()) * 0.15));
	}

	/**
	 * Called prior to EntityDamageEvent execution to apply modifications to the event's damage, such as reduction due
	 * to effects or armour.
	 */
	public function applyDamageModifiers(EntityDamageEvent $source) : void{
		$toughness = 0;
		$totalEpf = 0;
		foreach($this->armorInventory->getContents() as $item){
			if($item instanceof Armor){
				$toughness += $item->getToughness();
				$totalEpf += $item->getEnchantmentProtectionFactor($source);
			}
		}
		if($source->canBeReducedByArmor()){
			$damage = $source->getFinalDamage();
			$points = max(0, $this->getArmorPoints());
			// Only effective defence is capped. Extra armour still helps against stronger hits.
			$effectivePoints = min(20, max($points / 5, $points - $damage / (2 + max(0, $toughness) / 4)));
			if($source instanceof EntityDamageByEntityEvent){
				// Breach removes 15 percentage points of mitigation per level, down to zero.
				$effectivePoints = max(0, $effectivePoints - 25 * $source->getArmorPenetration());
			}
			$source->setModifier(-$damage * $effectivePoints / 25, EntityDamageEvent::MODIFIER_ARMOR);
		}

		$cause = $source->getCause();
		if($cause !== EntityDamageEvent::CAUSE_VOID && $cause !== EntityDamageEvent::CAUSE_STARVATION && $cause !== EntityDamageEvent::CAUSE_SUICIDE){
			if(($resistance = $this->effectManager->get(VanillaEffects::RESISTANCE())) !== null){
				$source->setModifier(-$source->getFinalDamage() * min(1, 0.2 * $resistance->getEffectLevel()), EntityDamageEvent::MODIFIER_RESISTANCE);
			}
			$source->setModifier(-$source->getFinalDamage() * min(20, max(0, $totalEpf)) / 25, EntityDamageEvent::MODIFIER_ARMOR_ENCHANTMENTS);
		}

		if($cause === EntityDamageEvent::CAUSE_FALLING_BLOCK && $this->armorInventory->getHelmet() instanceof Armor){
			$source->setModifier(-($source->getFinalDamage() / 4), EntityDamageEvent::MODIFIER_ARMOR_HELMET);
		}

		if($this->lastDamageCause !== null && $this->attackTime > 0){
			$previous = $this->lastDamageCause->getDamageForCooldown();
			if($previous >= $source->getFinalDamage()){
				$source->cancel();
			}
			$source->setModifier(-$previous, EntityDamageEvent::MODIFIER_PREVIOUS_DAMAGE_COOLDOWN);
		}
		$source->setModifier(-min($this->getAbsorption(), $source->getFinalDamage()), EntityDamageEvent::MODIFIER_ABSORPTION);
	}

	/**
	 * Called after EntityDamageEvent execution to apply post-hurt effects, such as reducing absorption or modifying
	 * armour durability.
	 * This will not be called by damage sources causing death.
	 */
	protected function applyPostDamageEffects(EntityDamageEvent $source) : void{
		$this->setAbsorption(max(0, $this->getAbsorption() + $source->getModifier(EntityDamageEvent::MODIFIER_ABSORPTION)));
		if($source->canBeReducedByArmor()){
			$this->damageArmor($source->getDamageForArmorWear());
		}

		if($source instanceof EntityDamageByEntityEvent && ($attacker = $source->getDamager()) !== null){
			$damage = 0;
			foreach($this->armorInventory->getContents() as $k => $item){
				if($item instanceof Armor && ($thornsLevel = $item->getEnchantmentLevel(VanillaEnchantments::THORNS())) > 0){
					if(mt_rand(0, 99) < $thornsLevel * 15){
						$this->damageItem($item, 3);
						$damage += ($thornsLevel > 10 ? $thornsLevel - 10 : 1 + mt_rand(0, 3));
					}else{
						$this->damageItem($item, 1); //thorns causes an extra +1 durability loss even if it didn't activate
					}

					$this->armorInventory->setItem($k, $item);
				}
			}

			if($damage > 0){
				$attacker->attack(new EntityDamageByEntityEvent($this, $attacker, EntityDamageEvent::CAUSE_MAGIC, $damage));
			}

			if($source->getModifier(EntityDamageEvent::MODIFIER_ARMOR_HELMET) < 0){
				$helmet = $this->armorInventory->getHelmet();
				if($helmet instanceof Armor){
					$finalDamage = $source->getFinalDamage();
					$this->damageItem($helmet, (int) round($finalDamage * 4 + Utils::getRandomFloat() * $finalDamage * 2));
					$this->armorInventory->setHelmet($helmet);
				}
			}
		}
	}

	/**
	 * Damages the worn armour according to the amount of damage given. Each 4 points (rounded down) deals 1 damage
	 * point to each armour piece, but never less than 1 total.
	 */
	public function damageArmor(float $damage) : void{
		$wear = max(floor($damage / 4), 1);
		$durabilityRemoved = $wear >= PHP_INT_MAX ? PHP_INT_MAX : (int) $wear;

		$armor = $this->armorInventory->getContents();
		foreach($armor as $slotId => $item){
			if($item instanceof Armor){
				$oldItem = clone $item;
				$this->damageItem($item, $durabilityRemoved);
				if(!$item->equalsExact($oldItem)){
					$this->armorInventory->setItem($slotId, $item);
				}
			}
		}
	}

	private function damageItem(Durable $item, int $durabilityRemoved) : void{
		$item->applyDamage($durabilityRemoved);
		if($item->isBroken()){
			$this->broadcastSound(new ItemBreakSound());
		}
	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->noDamageTicks > 0 && $source->getCause() !== EntityDamageEvent::CAUSE_SUICIDE){
			$source->cancel();
		}

		if($this->effectManager->has(VanillaEffects::FIRE_RESISTANCE()) && (
				$source->getCause() === EntityDamageEvent::CAUSE_FIRE
				|| $source->getCause() === EntityDamageEvent::CAUSE_FIRE_TICK
				|| $source->getCause() === EntityDamageEvent::CAUSE_LAVA
			)
		){
			$source->cancel();
		}

		if($source->getCause() !== EntityDamageEvent::CAUSE_SUICIDE){
			$this->applyDamageModifiers($source);
		}

		if($source instanceof EntityDamageByEntityEvent && (
			$source->getCause() === EntityDamageEvent::CAUSE_BLOCK_EXPLOSION ||
			$source->getCause() === EntityDamageEvent::CAUSE_ENTITY_EXPLOSION)
		){
			//TODO: knockback should not just apply for entity damage sources
			//this doesn't matter for TNT right now because the PrimedTNT entity is considered the source, not the block.
			$base = $source->getKnockBack();
			$source->setKnockBack($base - min($base, $base * $this->getHighestArmorEnchantmentLevel(VanillaEnchantments::BLAST_PROTECTION()) * 0.15));
		}

		parent::attack($source);

		if($source->isCancelled() || $source->isBlockedByShield()){
			return;
		}

		if($this->effectManager->has(VanillaEffects::INFESTED())){
			VanillaEffects::INFESTED()->onHurt($this);
		}

		// A stronger hit during immunity restarts the window, but doesn't repeat the initial knockback.
		$firstHit = $this->attackTime <= 0;
		$this->attackTime = $source->getAttackCooldown();
		if($firstHit){
			if($source instanceof EntityDamageByEntityEvent){
				$e = $source instanceof EntityDamageByChildEntityEvent ? $source->getChild() : $source->getDamager();
				if($e !== null){
					if($source instanceof EntityDamageByChildEntityEvent || ($e instanceof Projectile && $source->getCause() === EntityDamageEvent::CAUSE_PROJECTILE)){
						$motion = $e->getMotion();
						$deltaX = $motion->x;
						$deltaZ = $motion->z;
					}else{
						$deltaX = $this->location->x - $e->location->x;
						$deltaZ = $this->location->z - $e->location->z;
					}
					$this->knockBack($deltaX, $deltaZ, $source->getKnockBack(), $source->getVerticalKnockBackLimit());
				}
			}

			if($this->isAlive()){
				$this->doHitAnimation();
			}
		}

		if($this->isAlive()){
			$this->applyPostDamageEffects($source);
		}
	}

	protected function doHitAnimation() : void{
		$this->broadcastAnimation(new HurtAnimation($this));
	}

	public function knockBack(float $x, float $z, float $force = self::DEFAULT_KNOCKBACK_FORCE, ?float $verticalLimit = self::DEFAULT_KNOCKBACK_VERTICAL_LIMIT) : void{
		if($force === 0.0){
			return;
		}
		$f = sqrt($x * $x + $z * $z);
		if($f <= 0){
			return;
		}
		if(mt_rand() / mt_getrandmax() > $this->knockbackResistanceAttr->getValue()){
			$f = 1 / $f;

			$motionX = $this->motion->x / 2;
			$motionY = $this->motion->y / 2;
			$motionZ = $this->motion->z / 2;
			$motionX += $x * $f * $force;
			$motionY += $force;
			$motionZ += $z * $f * $force;

			$verticalLimit ??= $force;
			if($motionY > $verticalLimit){
				$motionY = $verticalLimit;
			}

			$this->setMotion(new Vector3($motionX, $motionY, $motionZ));
		}
	}

	public function setLastDamageCause(EntityDamageEvent $type) : void{
		parent::setLastDamageCause($type);
		// Record only accepted hits, before a lethal hit calls onDeath(). The child event also covers projectiles.
		if(!$this instanceof Human && $type instanceof EntityDamageByEntityEvent && ($damager = $type->getDamager()) instanceof Player){
			$this->lastPlayerHit = \WeakReference::create($damager);
			$this->lastPlayerHitTick = $this->ticksLived;
			$this->lastPlayerHitHand = $type->getHand();
		}
	}

	/** Mob loot can still be attributed to a player for five seconds after the last hit. */
	public function getLastAttackingPlayer() : ?Player{
		if($this->ticksLived - $this->lastPlayerHitTick > 100){
			return null;
		}
		$attacker = $this->lastPlayerHit?->get();
		return $attacker !== null && !$attacker->isClosed() ? $attacker : null;
	}

	/** Read the attacking hand at death. Projectile kills default to the main hand. */
	public function getLootingLevel() : int{
		$attacker = $this->getLastAttackingPlayer();
		return $attacker === null ? 0 : max(0, $this->lastPlayerHitHand->getInventory($attacker)->getItemInHand()->getEnchantmentLevel(VanillaEnchantments::LOOTING()));
	}

	/** The vanilla looting_enchant function rounds a continuous roll, so the two endpoints have half the weight. */
	protected function getLootingBonus(int $level) : int{
		return $level > 0 ? (int) round(Utils::getRandomFloat() * $level) : 0;
	}

	public function kill() : void{
		if(!$this->isAlive()){
			return;
		}

		$wind = $this->effectManager->has(VanillaEffects::WIND_CHARGED());
		$weaving = $this->effectManager->has(VanillaEffects::WEAVING());
		$oozing = $this->effectManager->has(VanillaEffects::OOZING());
		$position = $wind || $weaving || $oozing ? $this->getPosition() : null;
		parent::kill();

		if($position === null || !$position->isValid()){
			return;
		}
		if($wind){
			VanillaEffects::WIND_CHARGED()->onDeath($this, $position);
		}
		if($weaving){
			VanillaEffects::WEAVING()->onDeath($position);
		}
		if($oozing){
			VanillaEffects::OOZING()->onDeath($this, $position);
		}
	}

	protected function onDeath() : void{
		$dropLoot = $this->getWorld()->isGameRuleEnabled(GameRule::DO_MOB_LOOT);
		$ev = new EntityDeathEvent($this, $dropLoot ? $this->getDrops() : [], $dropLoot ? $this->getXpDropAmount() : 0);
		$ev->call();
		TrialSpawner::onMobDeath($this);
		foreach($ev->getDrops() as $item){
			$this->getWorld()->dropItem($this->location, $item);
		}

		//TODO: check death conditions (must have been damaged by player < 5 seconds from death)
		$this->getWorld()->dropExperience($this->location, SculkCatalyst::consumeExperience($this->location, $this->getWorld(), $ev->getXpDropAmount()));

		$this->startDeathAnimation();
	}

	protected function onDeathUpdate(int $tickDiff) : bool{
		if($this->deadTicks < $this->maxDeadTicks){
			$this->deadTicks += $tickDiff;
			if($this->deadTicks >= $this->maxDeadTicks){
				$this->endDeathAnimation();
			}
		}

		return $this->deadTicks >= $this->maxDeadTicks;
	}

	protected function startDeathAnimation() : void{
		$this->broadcastAnimation(new DeathAnimation($this));
	}

	protected function endDeathAnimation() : void{
		$this->despawnFromAll();
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		Timings::$livingEntityBaseTick->startTiming();

		$hasUpdate = parent::entityBaseTick($tickDiff);

		if($this->isAlive()){
			if($this->effectManager->tick($tickDiff)){
				$hasUpdate = true;
			}

			if($this->isInsideOfSolid()){
				$hasUpdate = true;
				$ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_SUFFOCATION, 1);
				$this->attack($ev);
			}

			if($this->doAirSupplyTick($tickDiff)){
				$hasUpdate = true;
			}

			if($this->armorInventory->hasTickableWornItems()){
				foreach($this->armorInventory->getContents() as $index => $item){
					$oldItem = clone $item;
					if($item->onTickWorn($this)){
						$hasUpdate = true;
						if(!$item->equalsExact($oldItem)){
							$this->armorInventory->setItem($index, $item);
						}
					}
				}
			}
		}

		if($this->attackTime > 0){
			$this->attackTime -= $tickDiff;
		}

		Timings::$livingEntityBaseTick->stopTiming();

		return $hasUpdate;
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		$oldX = $this->location->x;
		$oldZ = $this->location->z;

		parent::move($dx, $dy, $dz);

		if(!$this instanceof Player){
			$this->onSoulSpeedStep($oldX, $oldZ);
		}
		$frostWalkerLevel = $this->getFrostWalkerLevel();
		if($frostWalkerLevel > 0 && (abs($this->location->x - $oldX) > self::MOTION_THRESHOLD || abs($this->location->z - $oldZ) > self::MOTION_THRESHOLD)){
			$this->applyFrostWalker($frostWalkerLevel);
		}
	}

	/** Bedrock predicts player locomotion from the equipped items. Only server-driven currents need scaling here. */
	protected function applyCurrent(Vector3 $flow) : void{
		$level = $this->armorInventory->getBoots()->getEnchantmentLevel(VanillaEnchantments::DEPTH_STRIDER());
		if($level > 0 && $this->isInWater()){
			$scale = 1 - min(3, $level) / 3;
			$flow = new Vector3($flow->x * $scale, $flow->y, $flow->z * $scale);
		}
		parent::applyCurrent($flow);
	}

	/** For players, run after PlayerMoveEvent has accepted the destination. */
	protected function onSoulSpeedStep(float $oldX, float $oldZ) : void{
		if(!$this->onGround || ($this instanceof Player && !$this->hasFiniteResources())){
			return;
		}
		$level = $this->soulSpeedLevel ??= $this->armorInventory->getBoots()->getEnchantmentLevel(VanillaEnchantments::SOUL_SPEED());
		if($level <= 0 || (floor($oldX) === floor($this->location->x) && floor($oldZ) === floor($this->location->z))){
			return;
		}
		$block = $this->getWorld()->getBlock($this->location->subtract(0, 0.2, 0));
		if($block->getTypeId() !== BlockTypeIds::SOUL_SAND && $block->getTypeId() !== BlockTypeIds::SOUL_SOIL){
			return;
		}
		$this->getWorld()->addParticle($this->location, new SoulParticle());
		if(mt_rand(1, 100) <= 4){
			$boots = $this->armorInventory->getBoots();
			if($boots instanceof Armor && $boots->applyDamage(1)){
				$this->armorInventory->setBoots($boots);
				if($boots->isBroken()){
					$this->broadcastSound(new ItemBreakSound());
				}
			}
		}
	}

	protected function applyFrostWalker(int $level) : void{
		$radius = $level + 2;
		$world = $this->getWorld();

		$baseX = $this->location->getFloorX();
		$y = $this->location->getFloorY() - 1;
		$baseZ = $this->location->getFloorZ();

		$liquid = VanillaBlocks::WATER();
		$targetBlock = VanillaBlocks::FROSTED_ICE();
		if(EntityFrostWalkerEvent::hasHandlers()){
			$ev = new EntityFrostWalkerEvent($this, $radius, $liquid, $targetBlock);
			$ev->call();
			if($ev->isCancelled()){
				return;
			}
			$radius = $ev->getRadius();
			$liquid = $ev->getLiquid();
			$targetBlock = $ev->getTargetBlock();
		}

		for($x = $baseX - $radius; $x <= $baseX + $radius; $x++){
			for($z = $baseZ - $radius; $z <= $baseZ + $radius; $z++){
				$block = $world->getBlockAt($x, $y, $z);
				if(
					!$block->isSameState($liquid) ||
					$world->getBlockAt($x, $y + 1, $z)->getTypeId() !== BlockTypeIds::AIR ||
					count($world->getNearbyEntities(AxisAlignedBB::one()->offset($x, $y, $z))) !== 0
				){
					continue;
				}
				$world->setBlockAt($x, $y, $z, $targetBlock);
			}
		}
	}

	public function getFrostWalkerLevel() : int{
		return $this->frostWalkerLevel ??= $this->armorInventory->getBoots()->getEnchantmentLevel(VanillaEnchantments::FROST_WALKER());
	}

	/**
	 * Powder snow supports leather boots from above only. Keep this out of the
	 * shared block collision cache since it depends on equipment and stance.
	 */
	protected function clipPowderSnowFall(float $dy, float $dx = 0.0, float $dz = 0.0) : float{
		if($dy >= 0 || $this->isSneaking() || !$this->armorInventory->hasLeatherBoots()){
			return $dy;
		}
		$bb = $this->boundingBox;
		$world = $this->getWorld();
		for($top = (int) floor($bb->minY + 0.00001); $top > $bb->minY + $dy; --$top){
			// Test the footprint at the instant the feet cross this surface.
			$fraction = max(0.0, ($top - $bb->minY) / $dy);
			$offsetX = $dx * $fraction;
			$offsetZ = $dz * $fraction;
			for($x = (int) floor($bb->minX + $offsetX); $x < $bb->maxX + $offsetX; ++$x){
				for($z = (int) floor($bb->minZ + $offsetZ); $z < $bb->maxZ + $offsetZ; ++$z){
					$state = $world->getBlockStateIdAt($x, $top - 1, $z);
					if($state !== null && ($state >> Block::INTERNAL_STATE_DATA_BITS) === BlockTypeIds::POWDER_SNOW){
						return $top - $bb->minY;
					}
				}
			}
		}
		return $dy;
	}

	/**
	 * Ticks the entity's air supply, consuming it when underwater and regenerating it when out of water.
	 */
	protected function doAirSupplyTick(int $tickDiff) : bool{
		$ticks = $this->getAirSupplyTicks();
		$oldTicks = $ticks;
		if(!$this->canBreathe()){
			$this->setBreathing(false);

			if(($respirationLevel = $this->armorInventory->getHelmet()->getEnchantmentLevel(VanillaEnchantments::RESPIRATION())) <= 0 ||
				Utils::getRandomFloat() <= (1 / ($respirationLevel + 1))
			){
				$ticks -= $tickDiff;
				if($ticks <= -20){
					$ticks = 0;
					$this->onAirExpired();
				}
			}
		}elseif(!$this->isBreathing()){
			if($ticks < ($max = $this->getMaxAirSupplyTicks())){
				$ticks += $tickDiff * 5;
			}
			if($ticks >= $max){
				$ticks = $max;
				$this->setBreathing(true);
			}
		}

		if($ticks !== $oldTicks){
			$this->setAirSupplyTicks($ticks);
		}

		return $ticks !== $oldTicks;
	}

	/**
	 * Returns whether the entity can currently breathe.
	 */
	public function canBreathe() : bool{
		return $this->effectManager->has(VanillaEffects::WATER_BREATHING()) || $this->effectManager->has(VanillaEffects::CONDUIT_POWER()) || !$this->isUnderwater();
	}

	/**
	 * Returns whether the entity is currently breathing or not. If this is false, the entity's air supply will be used.
	 */
	public function isBreathing() : bool{
		return $this->breathing;
	}

	/**
	 * Sets whether the entity is currently breathing. If false, it will cause the entity's air supply to be used.
	 * For players, this also shows the oxygen bar.
	 */
	public function setBreathing(bool $value = true) : void{
		$this->breathing = $value;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns the number of ticks remaining in the entity's air supply. Note that the entity may survive longer than
	 * this amount of time without damage due to enchantments such as Respiration.
	 */
	public function getAirSupplyTicks() : int{
		return $this->breathTicks;
	}

	/**
	 * Sets the number of air ticks left in the entity's air supply.
	 */
	public function setAirSupplyTicks(int $ticks) : void{
		$this->breathTicks = $ticks;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Returns the maximum amount of air ticks the entity's air supply can contain.
	 */
	public function getMaxAirSupplyTicks() : int{
		return $this->maxBreathTicks;
	}

	/**
	 * Sets the maximum amount of air ticks the air supply can hold.
	 */
	public function setMaxAirSupplyTicks(int $ticks) : void{
		$this->maxBreathTicks = $ticks;
		$this->networkPropertiesDirty = true;
	}

	/**
	 * Called when the entity's air supply ticks reaches -20 or lower. The entity will usually take damage at this point
	 * and then the supply is reset to 0, so this method will be called roughly every second.
	 */
	public function onAirExpired() : void{
		$ev = new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 2);
		$this->attack($ev);
	}

	/**
	 * @return Item[]
	 */
	public function getDrops() : array{
		return [];
	}

	/**
	 * Returns the amount of XP this mob will drop on death.
	 */
	public function getXpDropAmount() : int{
		return 0;
	}

	/**
	 * @param true[] $transparent
	 * @phpstan-param array<int, true> $transparent
	 *
	 * @return Block[]
	 */
	public function getLineOfSight(int $maxDistance, int $maxLength = 0, array $transparent = []) : array{
		if($maxDistance > 120){
			$maxDistance = 120;
		}

		if(count($transparent) === 0){
			$transparent = null;
		}

		$blocks = [];
		$nextIndex = 0;

		foreach(VoxelRayTrace::inDirection($this->location->add(0, $this->size->getEyeHeight(), 0), $this->getDirectionVector(), $maxDistance) as $vector3){
			$block = $this->getWorld()->getBlockAt($vector3->x, $vector3->y, $vector3->z);
			$blocks[$nextIndex++] = $block;

			if($maxLength !== 0 && count($blocks) > $maxLength){
				array_shift($blocks);
				--$nextIndex;
			}

			$id = $block->getTypeId();

			if($transparent === null){
				if($id !== BlockTypeIds::AIR){
					break;
				}
			}else{
				if(!isset($transparent[$id])){
					break;
				}
			}
		}

		return $blocks;
	}

	/**
	 * @param true[] $transparent
	 * @phpstan-param array<int, true> $transparent
	 */
	public function getTargetBlock(int $maxDistance, array $transparent = []) : ?Block{
		$line = $this->getLineOfSight($maxDistance, 1, $transparent);
		if(count($line) > 0){
			return array_shift($line);
		}

		return null;
	}

	/**
	 * Changes the entity's yaw and pitch to make it look at the specified Vector3 position. For mobs, this will cause
	 * their heads to turn.
	 */
	public function lookAt(Vector3 $target) : void{
		$xDist = $target->x - $this->location->x;
		$zDist = $target->z - $this->location->z;

		$horizontal = sqrt($xDist ** 2 + $zDist ** 2);
		$vertical = $target->y - ($this->location->y + $this->getEyeHeight());
		$pitch = -atan2($vertical, $horizontal) / M_PI * 180; //negative is up, positive is down

		$yaw = atan2($zDist, $xDist) / M_PI * 180 - 90;
		if($yaw < 0){
			$yaw += 360.0;
		}

		$this->setRotation($yaw, $pitch);
	}

	protected function sendSpawnPacket(Player $player) : void{
		parent::sendSpawnPacket($player);

		$networkSession = $player->getNetworkSession();
		$networkSession->getEntityEventBroadcaster()->onMobArmorChange([$networkSession], $this);
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);

		$visibleEffects = [];
		foreach ($this->effectManager->all() as $effect) {
			if (!$effect->isVisible() || !$effect->getType()->hasBubbles()) {
				continue;
			}
			$visibleEffects[EffectIdMap::getInstance()->toId($effect->getType())] = $effect->isAmbient();
		}

		//TODO: HACK! the client may not be able to identify effects if they are not sorted.
		ksort($visibleEffects, SORT_NUMERIC);

		$effectsData = 0;
		$packedEffectsCount = 0;
		foreach ($visibleEffects as $effectId => $isAmbient) {
			$effectsData = ($effectsData << 7) |
				(($effectId & 0x3f) << 1) | //Why not use 7 bits instead of only 6? mojang...
				($isAmbient ? 1 : 0);

			if (++$packedEffectsCount >= 8) {
				break;
			}
		}
		$properties->setLong(EntityMetadataProperties::VISIBLE_MOB_EFFECTS, $effectsData);

		$properties->setShort(EntityMetadataProperties::AIR, $this->breathTicks);
		$properties->setShort(EntityMetadataProperties::MAX_AIR, $this->maxBreathTicks);

		$properties->setGenericFlag(EntityMetadataFlags::BREATHING, $this->breathing);
		$properties->setGenericFlag(EntityMetadataFlags::SNEAKING, $this->sneaking);
		$properties->setGenericFlag(EntityMetadataFlags::SPRINTING, $this->sprinting);
		$properties->setGenericFlag(EntityMetadataFlags::GLIDING, $this->gliding);
		$properties->setGenericFlag(EntityMetadataFlags::SWIMMING, $this->swimming);
	}

	protected function onDispose() : void{
		$this->armorInventory->removeAllViewers();
		$this->effectManager->getEffectAddHooks()->clear();
		$this->effectManager->getEffectRemoveHooks()->clear();
		parent::onDispose();
	}

	protected function destroyCycles() : void{
		unset(
			$this->armorInventory,
			$this->effectManager
		);
		parent::destroyCycles();
	}
}
