# De Bruin Sitebeheer

WordPress-plugin waarmee Claude via de MCP Adapter aan een site werkt: pagina's en berichten, Yoast-SEO, YOOtheme-builder en -thema-instellingen, menu's, media, redirects, llms.txt, caches en backups. De functies zijn geregistreerd via de WordPress Abilities API en heten `my-site/...` (die namen zijn uit de tijd dat de plugin My MCP Abilities heette en blijven zo, zodat bestaande koppelingen blijven werken).

In gebruik op:

- valleedelignac.com
- nogarette.nl
- dutchartoriginals.nl (nu nog de testomgeving nieuw.dutchartoriginals.nl)

## Wat er op een site moet staan

1. **MCP Adapter** van WordPress: https://github.com/WordPress/mcp-adapter (zip uit de laatste release).
2. **Deze plugin**: de zip `de-bruin-sitebeheer.zip` uit de [laatste release](https://github.com/Marijndebruin/de-bruin-sitebeheer/releases/latest), via Plugins > Nieuwe plugin > Plugin uploaden. Met WP-CLI: `wp plugin install https://github.com/Marijndebruin/de-bruin-sitebeheer/releases/latest/download/de-bruin-sitebeheer.zip --activate`.

Het MCP-adres van een site is daarna `https://<site>/wp-json/mcp/mcp-adapter-default-server`.

## Updates

De sites kijken zelf (ongeveer elke 12 uur) of er een nieuwe release is en tonen die onder Dashboard > Updates en bij Plugins, net als een plugin uit de WordPress-bibliotheek. Bijwerken is één klik. Wie het helemaal automatisch wil, zet bij de plugin "Automatische updates inschakelen" aan.

Een nieuwe versie uitbrengen:

1. Verhoog `Version:` in de header van `de-bruin-sitebeheer.php`.
2. Zet een sectie `## <versie>` bovenaan in `CHANGELOG.md`.
3. Commit, en push een tag: `git tag v1.8.0 && git push origin main v1.8.0`.

De GitHub Action `release.yml` controleert de PHP-syntax en of de tag bij de versie past, bouwt de zip en `update.json` en maakt de release. Daarna zien de sites de update.

## Claude koppelen

Iedereen die Claude met een site laat werken, heeft een eigen WordPress-account nodig met een eigen applicatiewachtwoord (Profiel > Applicatiewachtwoorden). Zo'n wachtwoord kun je per persoon of per computer intrekken zonder dat het gewone wachtwoord verandert.

In het configuratiebestand van de Claude-app (`claude_desktop_config.json`) komt:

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

Hiervoor moet Node.js 18 of hoger op de computer staan. Zet nooit een wachtwoord in deze repo: hij is openbaar.

## Rechten

Elke functie controleert de rechten van het WordPress-account. Functies met een `post_id` kijken of je dat specifieke bericht mag bewerken; publiceren vraagt publiceerrechten; thema-, optie- en beveiligingsfuncties vragen beheerdersrechten. Wie geen `unfiltered_html` heeft, kan via de builder geen scripts opslaan.

## Structuur

- `de-bruin-sitebeheer.php`: plugin-header, gedeelde helpers en de content- en SEO-functies
- `includes/builder.php`: YOOtheme-builder (secties, nodes, JSON valideren, preview-links, eigen CSS)
- `includes/site.php`: pagina-acties, revisies, media zoeken, menu's, SEO-overzicht
- `includes/maintenance.php`: zoek-en-vervang, thema-config, redirects, head-snippets, beveiligingsopties, opties, media, caches en backups
- `includes/updater.php`: updatemeldingen uit de GitHub-releases
- `scripts/build-zip.sh`: bouwt `dist/de-bruin-sitebeheer.zip` voor handmatige installatie
