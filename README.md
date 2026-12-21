# My MCP Abilities

WordPress-plugin die eigen MCP-abilities registreert via de WordPress Abilities API. Claude kan daarmee via de MCP Adapter op een site werken: pagina's en berichten, Yoast-SEO, YOOtheme-builder en -thema-instellingen, menu's, media, redirects, llms.txt, caches en backups.

In gebruik op:

- valleedelignac.com
- nogarette.nl
- nieuw.dutchartoriginals.nl (testomgeving Dutch Art Originals)

## Wat er op een site moet staan

1. **MCP Adapter** van WordPress: https://github.com/WordPress/mcp-adapter (zip uit de laatste release).
2. **Deze plugin**: bouw de zip met `scripts/build-zip.sh` en upload `dist/my-mcp-abilities-<versie>.zip` via Plugins > Nieuwe plugin > Plugin uploaden. Met WP-CLI kan het ook: `wp plugin install <pad-naar-zip> --activate --force`.

Het MCP-adres van een site is daarna `https://<site>/wp-json/mcp/mcp-adapter-default-server`.

## Claude koppelen

Iedereen die Claude met een site laat werken, heeft een eigen WordPress-account nodig met een eigen applicatiewachtwoord (Profiel > Applicatiewachtwoorden). Zo'n wachtwoord kun je per persoon of per computer intrekken zonder dat het gewone wachtwoord verandert.

In de Claude-app (Instellingen > Developer > Edit Config) komt in `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "wordpress-<site>": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://<site>/wp-json/mcp/mcp-adapter-default-server",
        "WP_API_USERNAME": "<gebruikersnaam>",
        "WP_API_PASSWORD": "<applicatiewachtwoord>"
      }
    }
  }
}
```

Hiervoor moet Node.js 18 of hoger op de computer staan. Zet het wachtwoord nooit in deze repo.

## Structuur

- `my-mcp-abilities.php`: plugin-header, gedeelde helpers en de content- en SEO-abilities
- `includes/builder.php`: YOOtheme-builder (secties, nodes, JSON valideren, preview-links)
- `includes/site.php`: thema-config, opties, menu's, media, redirects, head-snippets, llms.txt
- `includes/maintenance.php`: caches, backups, revisies en beveiligingsopties

## Nieuwe versie

Verhoog `Version:` in de header van `my-mcp-abilities.php`, bouw de zip en installeer hem op elke site waar de plugin draait.
