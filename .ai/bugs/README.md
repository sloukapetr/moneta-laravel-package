# Chyby – moneta-laravel-package

Evidence chyb tohoto repozitáře. Úkoly jsou v `.ai/tasks/`, chyby tady. Pravidla platí stejně ve všech repech (obě aplikace a všechny balíčky, rozhodnutí 17. 12. 2026).

## Pravidla
- Jedna chyba = jeden řádek v tabulce níž. Podrobnosti, když jsou potřeba, v souboru `.ai/bugs/BNNN-kratky-nazev.md` (Popis, Jak vyvolat, Očekávané, Skutečné, Příčina, Oprava, Ověřeno).
- Číslo `BNNN` je v každém repu vlastní a postupné, nikdy se znovu nepoužije.
- Chyba patří do repa, kde je její příčina. Chyba balíčku nalezená v aplikaci se zapíše do balíčku a v aplikaci jen odkazem (`system-admin B003`).
- **Kdo zapisuje:** Claude (z Petrova hlášení, kontroly úkolu, logů, Horizonu), Cursor (chyba, na kterou narazí mimo rozsah svého úkolu: zapíše ji a neopravuje), Petr.
- **Oprava** jde vždy přes úkol v `.ai/tasks/`. Úkol má v Kontextu „Opravuje BNNN“, commit `NNN: Název (BNNN)`. Drobná oprava může být součástí jiného úkolu, pak je v jeho Krocích.
- Po opravě se v tabulce vyplní úkol a stav. Řádky se nemažou, opravené zůstávají jako historie.

**Stav:** `nová` · `potvrzená` · `v řešení` (je úkol) · `opraveno` (úkol hotový) · `ověřeno` (Petr nebo Claude ověřil na dev/prod) · `nebude` (důvod do poznámky)

**Závažnost:** `kritická` (data, peníze, bezpečnost, výpadek) · `vysoká` (funkce nejde) · `střední` (jde obejít) · `nízká` (vzhled, text)

| # | Chyba | Kde | Závažnost | Stav | Úkol | Nahlášeno | Poznámka |
|---|---|---|---|---|---|---|---|
