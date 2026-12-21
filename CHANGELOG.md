# Changelog

## 1.7.1

- Beveiliging: zoek-en-vervang slaat alleen nog op voor accounts met `unfiltered_html` (beheerders); anderen kunnen een dry run doen. Een vervanging kan uit losse stukjes of regex-terugverwijzingen alsnog een script samenstellen, dus alleen de vervangtekst filteren was niet genoeg.

## 1.7.0

- Nieuwe naam: De Bruin Sitebeheer (was My MCP Abilities). De map heet nu `de-bruin-sitebeheer`; de functienamen (`my-site/...`) zijn gelijk gebleven.
- Updatemeldingen: de site toont een nieuwe versie uit de GitHub-releases onder Dashboard > Updates.
- Beveiliging: abilities met een `post_id` controleren nu of je dat specifieke bericht mag bewerken, niet alleen of je berichten in het algemeen mag bewerken.
- Beveiliging: publiceren, privé zetten en inplannen vragen de publiceerrechten van het berichttype.
- Beveiliging: een revisie terugzetten controleert de pagina waar de revisie bij hoort; een afwijkend `post_id` wordt geweigerd.
- Beveiliging: lijsten tonen alleen berichten die je mag lezen, en alleen berichttypes die je mag bewerken.
- Beveiliging: `yootheme-node` met `copy` vraagt bewerkrechten op de bronpagina.
- Beveiliging: wie geen `unfiltered_html` heeft, kan via builder-props en zoek-en-vervang geen scripts of `javascript:`-links meer opslaan.

## 1.6.2

- Laatste versie onder de naam My MCP Abilities.
