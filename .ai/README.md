# Pokyny pro AI – moneta-laravel-package

| Kde | Co | Kdo čte |
|---|---|---|
| `rules/*.md` | pravidla balíčku | Cursor |
| `tasks/NNN-*.md` a `tasks/README.md` | zadání a jejich přehled, jeden úkol = jeden commit | Cursor |
| `bugs/README.md` | **chyby a jejich stav** (`BNNN`), podrobnosti v `bugs/BNNN-*.md` | všichni; zapisuje Claude, Cursor i Petr |
| `specs/*` | specifikace a podklady | všichni |

Balíček je obecný a používají ho aplikace ŘídímTo a it-elektro (workspace `C:\laragon\www\ridimto__it-elektro.code-workspace`). Zadání a pravidla píše chat v projektu „ŘídímTo + it-elektro“ (Claude), kód píše Cursor.

## Úkoly a chyby
- **Úkol** (`tasks/`) = co se má udělat. **Chyba** (`bugs/`) = co nefunguje, jak má. Obojí má vlastní přehled se stavem.
- Chyba balíčku nalezená v aplikaci se zapíše sem a v aplikaci jen odkazem (`moneta-laravel-package BNNN`). Pravidla, stavy a závažnost jsou v hlavičce `bugs/README.md`.
- Oprava chyby je vždy úkol s „Opravuje BNNN“ v Kontextu a `(BNNN)` v commitu, vydání nové verze s opravou v CHANGELOG. Po dokončení úkolu Cursor přepne chybu na `opraveno` a doplní úkol a verzi.
- Cursor, který při úkolu narazí na chybu mimo jeho rozsah, ji zapíše (stav `nová`) a neopravuje.
