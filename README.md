<p align="center">
	<a href="https://aquarelay.dev">
       <img src=".github/readme/banner.png" alt="The AquaRelay logo" title="AquaRelay" loading="eager" />
	</a><br>
	<b>Blazingly fast, lightweight, and easy to use Minecraft: Bedrock Edition proxy server written in PHP</b>
</p>

<p align="center">
	<a href="https://github.com/xRookieFight/AquaRelay/actions/workflows/php.yml">
      <img src="https://github.com/xRookieFight/AquaRelay/actions/workflows/php.yml/badge.svg" alt="Build Status" />
    </a>
	<a href="https://discord.gg/DYSEf2WGPQ">
      <img src="https://img.shields.io/discord/373199722573201408?label=discord&color=7289DA&logo=discord" alt="Discord" />
    </a>
	<br>
	<a href="https://github.com/xRookieFight/AquaRelay/releases">
      <img alt="GitHub all releases" src="https://img.shields.io/github/downloads/xRookieFight/AquaRelay/total?label=downloads">
    </a>
    <a href="https://www.gnu.org/licenses/lgpl-3.0.html" target="_blank">
      <img alt="License: LGPL-3" src="https://img.shields.io/badge/License-LGPL--3-yellow.svg" />
    </a>
</p>

---

## Features
- Fast transfer support between Bedrock servers
- Supports **PocketMine-MP**, **Nukkit**, and **PowerNukkitX**
- Lightweight and minimal resource usage
- Easy configuration with simple YAML files
- Plugin-friendly architecture
- Modern PHP codebase
- Actively maintained and open source

---

## Requirements
- **PHP 8.3 or higher**
- The [datachannel](https://github.com/altayofficial/ext-datachannel) PHP extension, for players on 1.26.50 and newer
- Supported OS: Linux, macOS, Windows
- A Bedrock-compatible server (PocketMine-MP / Nukkit / PowerNukkitX)

---

## Installation

### Download
You can download the latest release from:
https://github.com/AquaRelay/AquaRelay/releases

### Setup
1. Download PHP (minimum 8.3)
2. Make a folder of your server. Put the `AquaRelay.phar` file and start script files into the folder.
3. Start the server using the start script files.
4. Change the `config.yml` file

### Network

Players on 1.26.50 and newer connect over NetherNet, older ones over RakNet. With the default settings, these ports have to be open:

| Port | Used for |
| --- | --- |
| 19132 UDP | RakNet |
| 19132 TCP | Joining over NetherNet |
| 7551 UDP | Finding the proxy on the local network |
| Any free UDP port | Game traffic over NetherNet |

Behind a firewall, set `udp-port` or `udp-port-range` in the `nethernet` section of `config.yml`, so the game traffic only uses ports you opened. Behind NAT, also put your public IP into `advertise-addresses`.

Backends are reached over the same transport as the player. If a backend only supports one of them, set its `transport` to `raknet` or `nethernet`.

---

## Usage

Once running, players can:

* Join through the proxy address
* Seamlessly transfer between servers
* Experience reduced connection latency

AquaRelay acts as a transparent layer between clients and backend servers.

---

## Development

### Adding to your development

```bash
 composer require aquarelay/aquarelay
```

### Running from source

```bash
git clone https://github.com/AquaRelay/AquaRelay.git
cd AquaRelay
composer install
php AquaRelay.php
```

### Contributing

We welcome all contributions ❤️
Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.

---

## Support

* 💬 Discord: [https://discord.gg/VBjqNgCPq4](https://discord.gg/VBjqNgCPq4)
* 🐞 Issues: [https://github.com/AquaRelay/AquaRelay/issues](https://github.com/AquaRelay/AquaRelay/issues)

---

## License

This project is licensed under the **LGPL-3.0** License.
See the [LICENSE](LICENSE) file for details.
