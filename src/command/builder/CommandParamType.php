<?php

/*
 *
 *                            _____      _
 *     /\                    |  __ \    | |
 *    /  \   __ _ _   _  __ _| |__) |___| | __ _ _   _
 *   / /\ \ / _` | | | |/ _` |  _  // _ \ |/ _` | | | |
 *  / ____ \ (_| | |_| | (_| | | \ \  __/ | (_| | |_| |
 * /_/    \_\__, |\__,_|\__,_|_|  \_\___|_|\__,_|\__, |
 *               |_|                              |___/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author AquaRelay Team
 * @link https://www.aquarelay.dev/
 *
 */

declare(strict_types=1);

namespace aquarelay\command\builder;

/**
 * Supported parameter types for command overloads and client auto completion.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
enum CommandParamType : string
{
	case STRING = 'string';
	case INT = 'int';
	case FLOAT = 'float';
	case BOOL = 'bool';
	case ENUM = 'enum';
	case SERVER = 'server';
	case PLAYER = 'player';
	case RAW_TEXT = 'raw_text';
}
