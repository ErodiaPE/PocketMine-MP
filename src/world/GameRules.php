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

namespace pocketmine\world;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\mcpe\protocol\types\BoolGameRule;
use pocketmine\utils\Utils;
use function is_bool;
use function is_int;
use function strtolower;

/** @internal Game rules of a world. Use World::getGameRule() and World::setGameRule(). */
final class GameRules{
	/** Separate from the vanilla tags, so that imported worlds don't change behaviour silently. */
	private const TAG_GAME_RULES = "PMGameRules";

	/** @var array<string, bool|int> only the rules which were set explicitly */
	private array $values = [];

	public function __construct(private int $defaultRandomTickSpeed = World::DEFAULT_TICKED_BLOCKS_PER_SUBCHUNK_PER_TICK){}

	public function load(CompoundTag $worldData) : void{
		$tag = $worldData->getTag(self::TAG_GAME_RULES);
		if(!$tag instanceof CompoundTag){
			return;
		}
		foreach(GameRule::cases() as $rule){
			$stored = $tag->getTag($rule->value);
			$value = $stored instanceof ByteTag ? $stored->getValue() !== 0 : ($stored instanceof IntTag ? $stored->getValue() : null);
			if($value !== null && $rule->isValid($value)){
				$this->values[$rule->value] = $value;
			}
		}
	}

	public function save(CompoundTag $worldData) : void{
		if($this->values === []){
			return;
		}
		$tag = CompoundTag::create();
		foreach(Utils::stringifyKeys($this->values) as $name => $value){
			$tag->setTag($name, is_bool($value) ? new ByteTag($value ? 1 : 0) : new IntTag($value));
		}
		$worldData->setTag(self::TAG_GAME_RULES, $tag);
	}

	public function get(GameRule $rule) : bool|int{
		return $this->values[$rule->value] ?? ($rule === GameRule::RANDOM_TICK_SPEED ? $this->defaultRandomTickSpeed : $rule->getDefault());
	}

	public function isEnabled(GameRule $rule) : bool{
		return $this->get($rule) === true;
	}

	public function getInt(GameRule $rule) : int{
		$value = $this->get($rule);
		return is_int($value) ? $value : throw new \InvalidArgumentException("$rule->value isn't an integer rule");
	}

	public function set(GameRule $rule, bool|int $value) : void{
		if(!$rule->isValid($value)){
			throw new \InvalidArgumentException("Invalid value for game rule $rule->value");
		}
		$this->values[$rule->value] = $value;
	}

	/**
	 * Integer rules only matter to the server.
	 *
	 * @return array<string, BoolGameRule>
	 */
	public function toNetwork() : array{
		$result = [];
		foreach(GameRule::cases() as $rule){
			$value = $this->get($rule);
			if(is_bool($value)){
				$result[strtolower($rule->value)] = new BoolGameRule($value, false);
			}
		}
		$result["naturalregeneration"] = new BoolGameRule(false, false); //Hack for client side regeneration
		$result["locatorbar"] = new BoolGameRule(false, false); //Disable client-side tracking of nearby players
		return $result;
	}
}
