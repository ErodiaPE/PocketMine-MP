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

namespace pocketmine\command\defaults;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\command\utils\InvalidCommandSyntaxException;
use pocketmine\lang\KnownTranslationFactory;
use pocketmine\permission\DefaultPermissionNames;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat;
use pocketmine\world\GameRule;
use function array_map;
use function count;
use function implode;
use function is_bool;

class GameRuleCommand extends VanillaCommand{

	public function __construct(){
		parent::__construct(
			"gamerule",
			KnownTranslationFactory::commands_gamerule_description(),
			KnownTranslationFactory::pocketmine_command_gamerule_usage()
		);
		$this->setPermission(DefaultPermissionNames::COMMAND_GAMERULE);
	}

	public function execute(CommandSender $sender, string $commandLabel, array $args){
		if(count($args) > 2){
			throw new InvalidCommandSyntaxException();
		}

		$rule = null;
		if(count($args) > 0){
			$rule = GameRule::fromName($args[0]);
			if($rule === null){
				$sender->sendMessage(KnownTranslationFactory::commands_gamerule_norule($args[0])->prefix(TextFormat::RED));
				return true;
			}
		}

		if($rule === null || count($args) === 1){
			$world = $sender instanceof Player ? $sender->getWorld() : $sender->getServer()->getWorldManager()->getDefaultWorld();
			if($world !== null){
				$sender->sendMessage(implode(", ", array_map(
					fn(GameRule $rule) => $rule->value . " = " . self::format($world->getGameRule($rule)),
					$rule === null ? GameRule::cases() : [$rule]
				)));
			}
			return true;
		}

		$value = $rule->parse($args[1]);
		if($value === null){
			$sender->sendMessage(KnownTranslationFactory::commands_gamerule_type_invalid($rule->value)->prefix(TextFormat::RED));
			return true;
		}
		foreach($sender->getServer()->getWorldManager()->getWorlds() as $world){
			$world->setGameRule($rule, $value);
		}
		Command::broadcastCommandMessage($sender, KnownTranslationFactory::commands_gamerule_success($rule->value, self::format($value)));
		return true;
	}

	private static function format(bool|int $value) : string{
		return is_bool($value) ? ($value ? "true" : "false") : (string) $value;
	}
}
