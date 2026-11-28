# Hostim pilot runbook

## Stato e risorse

- Il progetto trial `businessregistry-pilot` in `eu-center` è stato eliminato il 28 novembre 2026 su richiesta dell'utente; l'ID storico era `hpr-6bcb544f`.
- La verifica successiva con `hostim projects ls` non ha mostrato risorse. L'URL `https://738f527b.eu-center.hostim.dev` non è più attivo.
- Prima della rimozione il progetto aveva il backend privato `backend` (`sa-1-1`), il frontend pubblico `frontend` (`sa-2-2`) e MySQL `businessreg-mysql` (`sm-1`).
- Il login admin era stato verificato dopo aver impostato `APP_TOKEN_SECRET` a una lunghezza di almeno 32 caratteri.
- Non sono stati importati dati locali né creati dati applicativi di test; il database poteva contenere schema e account iniziale.
- Per un nuovo progetto occorre creare nuove risorse e usare il nuovo ID; quello storico non è riutilizzabile.

## File dei segreti

Il file locale `/home/santo/.config/hostim/backend.env` è stato conservato con permessi `600`, fuori dal repository. Non è stato copiato in questo documento. Poiché il progetto e il database pilot sono stati eliminati, i valori DB contenuti nel file sono obsoleti; non usarlo direttamente per un nuovo deploy.

Per un nuovo deploy creare credenziali DB e segreti nuovi; non riutilizzare quelli del pilot o dell'ambiente di sviluppo.

## Passaggi manuali già eseguiti

1. Accesso alla console Hostim e creazione del progetto trial `businessregistry-pilot` nella regione `eu-center`.
2. Presenza del database MySQL gestito `businessreg-mysql`.
3. Creazione della chiave Bastion locale `~/.ssh/hostim-businessregistry-pilot` e aggiunta della relativa chiave pubblica alla scheda Bastion del progetto. La chiave privata non va condivisa; il comando esatto usato per crearla non è rimasto nella cronologia disponibile, quindi non rigenerarla sopra il file esistente.
4. Creazione del file locale `backend.env`, inserimento delle variabili del backend e protezione del file con permessi `600`.
5. Deploy del backend privato e del frontend pubblico.
6. Login verificato; l'errore HTTP 500 era causato da `APP_TOKEN_SECRET` troppo corto. Il segreto è stato aggiornato localmente e il backend ridistribuito.

## Comandi

Eseguire i comandi di deploy dalla directory del progetto:

```bash
cd /home/santo/progetti/mio-primo-devops
mkdir -p /home/santo/.config/hostim
chmod 600 /home/santo/.config/hostim/backend.env
```

Generare un nuovo segreto casuale per `APP_TOKEN_SECRET` quando necessario:

```bash
openssl rand -hex 32
```

Inserire il risultato nella riga `APP_TOKEN_SECRET=` del file locale `backend.env`; non aggiungere una seconda riga con lo stesso nome e non riportare il valore in chat.

Per i comandi seguenti, sostituire il valore segnaposto con l'ID del nuovo progetto Hostim:

```bash
export HOSTIM_PROJECT_ID="INSERIRE_ID_NUOVO"
```

Prima del deploy aggiornare `backend.env` con i riferimenti e le credenziali del nuovo MySQL e generare nuovi segreti; il file conservato non è pronto all'uso.

Deploy del backend:

```bash
npx -y hostim -p "$HOSTIM_PROJECT_ID" deploy backend \
  --source . --plan sa-1-1 --port 80 --public=false \
  --env-file /home/santo/.config/hostim/backend.env
```

Deploy del frontend, con proxy API verso il backend interno. Il comando è ricostruito dalla configurazione verificata; l'invocazione storica esatta non è rimasta nella cronologia disponibile:

```bash
npx -y hostim -p "$HOSTIM_PROJECT_ID" deploy frontend \
  --source ./app-mobile --plan sa-2-2 --port 80 --public \
  --env API_HOST=app-backend-service
```

Verifica delle app e lettura dei log:

```bash
npx -y hostim apps ls -p "$HOSTIM_PROJECT_ID"
npx -y hostim -p "$HOSTIM_PROJECT_ID" logs backend
```

Accesso SSH di diagnostica, se necessario:

```bash
npx -y hostim -p "$HOSTIM_PROJECT_ID" exec backend \
  --identity ~/.ssh/hostim-businessregistry-pilot -- \
  sh -c 'tail -n 100 /var/www/html/logs/2026-11-28.log'
```

Il file giornaliero indicato nell'ultimo comando non era presente; per i log disponibili usare prima `hostim logs backend`.

Rimozione del vecchio progetto, già eseguita (non riutilizzare: il progetto non esiste più):

```bash
npx -y hostim projects rm hpr-6bcb544f --yes
```

## Correzioni tecniche locali del pilot

- `.gitignore` consente di includere `docker/apache-businessregistry.conf` nel contesto di build.
- `config/loader.php` tollera il caricamento ripetuto e ha un test di regressione.
- Mantenere queste correzioni nei successivi aggiornamenti e build del backend.

## Prima di ripetere il deploy

- Verificare che il progetto e il riepilogo dei piani siano quelli attesi.
- Usare esclusivamente dati sintetici nel pilot.
- Verificare che il backend resti privato e il frontend punti a `app-backend-service`.
- Per produzione predisporre dominio, certificati, backup e segreti nuovi; completare le verifiche di privacy e sicurezza prima di caricare dati reali.
