# Filox File Manager

🇮🇹 Italiano · [🇬🇧 English](README.en.md)

**Il file manager web per il tuo server Linux: un solo file PHP, in italiano e in inglese.**

Filox ti permette di gestire file e cartelle del server dal browser, come il File Manager dei pannelli di hosting (cPanel e simili). Puoi creare, modificare, caricare e scaricare file, comprimere ed estrarre archivi ZIP e cambiare i permessi. Si installa copiando un solo file, non richiede database e non ha bisogno di Node.js, Composer o altri servizi.

![Schermata principale di Filox](screenshot/filox-principale.png)

**Versione:** 1.0 · **Licenza:** GNU GPL v3 · **Lingue:** italiano, inglese · **Requisiti:** PHP 8.1 o superiore

---

## Indice

1. [Perché Filox](#perché-filox)
2. [Funzioni](#funzioni)
3. [Cosa Filox non fa](#cosa-filox-non-fa)
4. [Sicurezza](#sicurezza)
5. [Requisiti](#requisiti)
6. [Installazione](#installazione)
7. [Configurazione](#configurazione)
8. [Aggiornamento e disinstallazione](#aggiornamento-e-disinstallazione)
9. [Domande frequenti](#domande-frequenti)
10. [Sostieni Filox](#sostieni-filox)
11. [Autore, licenza e crediti](#autore-licenza-e-crediti)

---

## Perché Filox

Molti file manager web, quando estrai un archivio ZIP in una cartella che contiene già gli stessi file, **non li sostituiscono**: creano copie come `index (1).php` o cartelle duplicate. Per chi aggiorna un sito caricando uno ZIP questo è un problema serio.

Filox è nato per risolverlo. Prima di estrarre ti mostra quali file esistono già e ti lascia scegliere cosa fare, file per file o per tutti insieme: **sovrascrivere**, **saltare** o **annullare**. Non crea mai copie con numeri.

![Gestione dei conflitti durante l'estrazione ZIP](screenshot/filox-estrazione-zip.png)

---

## Funzioni

### File e cartelle
- Creare file e cartelle, rinominare, eliminare (con conferma), copiare, tagliare e incollare.
- **Duplica:** crea una copia nella stessa cartella con il nome che scegli (proposto: `nome - copia.ext`). Non sovrascrive mai un elemento esistente.
- Copiare o spostare in un'altra cartella scelta da un albero.
- **Trascinamento:** trascina file e cartelle su una cartella (nell'elenco, nell'albero a sinistra, nei preferiti o nel percorso in alto) per spostarli. Tenendo premuto **Ctrl** (Windows/Linux) o **⌥ Option** (Mac) vengono copiati.
- Se nella destinazione esistono già elementi con lo stesso nome, Filox chiede cosa fare. Le cartelle vengono **unite**: i file uguali vengono sostituiti, gli altri restano al loro posto.
- Selezione singola e multipla (clic, Ctrl/⌘ + clic, Maiusc + clic, casella "seleziona tutto").
- Menu contestuale con il tasto destro.
- **Copia percorso:** copia negli appunti il percorso completo sul server (es. `/var/www/html/index.php`).
- **Proprietà** di ogni elemento: percorso completo, tipo, dimensione, date, permessi, proprietario. Per le cartelle calcola la dimensione totale; per i file calcola il **checksum MD5 o SHA-256**, da copiare con un clic (utile per verificare che un file caricato sia identico all'originale).

### Interfaccia
- Barra delle operazioni in alto, albero delle cartelle a sinistra, elenco al centro.
- **Due viste:** **elenco** con colonne (nome, dimensione, tipo, data di modifica, permessi, proprietario) oppure **griglia** con le **miniature delle immagini**. Ordinamento per nome, dimensione, tipo o data, con le cartelle sempre in cima.
- **Cartelle preferite:** si aggiungono con la stellina ☆ accanto al percorso o dal tasto destro e compaiono in cima alla colonna di sinistra. Restano corrette anche quando una cartella viene rinominata o spostata con Filox.
- **Filtro rapido:** basta cominciare a scrivere sull'elenco per vedere solo gli elementi che contengono quel testo; Esc lo cancella.
- **File nascosti** (quelli che iniziano con il punto, es. `.htaccess`): si mostrano o si nascondono dalle Impostazioni. Quando sono nascosti, la barra di stato indica quanti sono.
- **Spazio libero sul disco** nella barra di stato, con una barra che diventa rossa sopra il 90% di occupazione.
- Percorso cliccabile e percorso completo sul server sempre visibile.
- Icone diverse per tipo di file (PHP, HTML, immagini, PDF, archivi, testo…).
- Si adatta a tablet e telefoni: l'albero diventa un pannello a scomparsa.
- Il tasto Indietro del browser funziona: ogni cartella ha il suo indirizzo.

### Personalizzazione
Dal menu dell'utente in alto a destra → **Impostazioni**. Le scelte vengono salvate per ogni utente sul server, quindi le ritrovi su qualsiasi computer e browser.

| Impostazione | Scelte |
|---|---|
| **Lingua** | Automatica (in base al browser), Italiano, English |
| **Tema** | Automatico (segue il sistema operativo), Chiaro, Scuro. Anche l'editor diventa scuro. |
| **Vista** | Elenco o Griglia |
| **File nascosti** | Mostrati o nascosti |
| **Fuso orario** | Quello del browser, UTC/GMT o qualsiasi fuso del mondo (es. `Europe/Rome`, `America/New_York`) |
| **Formato ora** | 24 ore o 12 ore (AM/PM) |
| **Editor** | Dimensione del testo e "a capo automatico" all'apertura |

Il fuso orario serve quando il server e chi lo usa si trovano in posti diversi: tutte le date dei file vengono mostrate nell'ora scelta, con un'anteprima mentre la imposti.

La lingua si può cambiare anche dalla pagina di accesso, con i link **Italiano · English** in fondo.

![Impostazioni](screenshot/filox-impostazioni.png)

![Tema scuro e vista a griglia con le miniature](screenshot/filox-scuro-griglia.png)

### Upload e download
- Caricamento di file e **cartelle intere**, dal pulsante o **trascinandoli dal computer** nella finestra o direttamente sopra una cartella.
- Barra di avanzamento per ogni file e totale, con possibilità di annullare.
- **File grandi senza limiti di PHP:** il caricamento avviene a blocchi, quindi non serve modificare `upload_max_filesize` nel `php.ini`. Se la connessione ha un'interruzione momentanea, il blocco viene ritentato.
- Se un file esiste già puoi scegliere: **sovrascrivi**, **rinomina** (es. `foto (1).jpg`, solo se lo scegli tu) oppure **salta**.
- Download di un singolo file (con ripresa per i file grandi) o di **più elementi insieme in un unico ZIP**.

### Editor integrato
- Per PHP, HTML, CSS, JavaScript, JSON, XML, .htaccess, Markdown, SQL, YAML, testo e molti altri formati.
- Evidenziazione della sintassi, numeri di riga, ricerca, "vai alla riga", a capo automatico, tema chiaro o scuro, dimensione del testo regolabile.
- Salvataggio con il pulsante o **Ctrl+S / ⌘+S**.
- Avviso di modifiche non salvate e conferma prima di chiudere.
- Se il file è stato modificato da altri dopo l'apertura, Filox avvisa prima di sovrascriverlo.
- Rispetta la codifica del file (UTF-8, anche con BOM, oppure Windows-1252 per i vecchi file).
- I file binari non vengono aperti nell'editor.

![Editor integrato](screenshot/filox-editor.png)

### Archivi ZIP
- **Creazione** di archivi ZIP da file e cartelle selezionati.
- **Visualizzazione** del contenuto di un archivio senza estrarlo.
- **Estrazione** nella cartella corrente, in una nuova cartella con il nome dell'archivio o in qualsiasi altra cartella.
- **Gestione dei conflitti:** elenco dei file già esistenti con scelta per singolo file o per tutti (Sovrascrivi tutti / Salta tutti / Annulla tutto). Funziona anche con le cartelle e quando un file prende il posto di una cartella o viceversa.
- La sovrascrittura **sostituisce davvero** il file. Il nuovo contenuto viene scritto in un file temporaneo e verificato; solo dopo prende il posto del vecchio. Se i dati nell'archivio sono danneggiati, il file esistente non viene toccato.

### Permessi Linux
- Visualizzazione di permessi, proprietario e gruppo.
- Modifica dei permessi con le caselle Lettura / Scrittura / Esecuzione per proprietario, gruppo e altri, oppure con il valore numerico (644, 755, 775…) e i pulsanti rapidi.
- Applicazione ricorsiva al contenuto delle cartelle, con valori diversi per cartelle e file (es. 755 e 644).

### Ricerca e anteprime
- Ricerca per nome, parte del nome, estensione o con caratteri jolly (es. `*.php`), solo nella cartella corrente o anche nelle sottocartelle, con l'opzione di cercare **dentro i file di testo**.
- Anteprima di immagini (con ingrandimento, adattamento e scorrimento tra le immagini della cartella), PDF, audio, video e file di testo.

### Scorciatoie da tastiera

| Tasto | Azione |
|---|---|
| Invio / doppio clic | Apri cartella o file |
| Canc (su Mac: fn + ⌫) | Elimina |
| F2 | Rinomina |
| Ctrl/⌘ + A | Seleziona tutto |
| Ctrl/⌘ + C, X, V | Copia, taglia, incolla |
| ⌫ (Backspace) | Cartella superiore |
| ↑ ↓ | Sposta la selezione |
| F5 | Aggiorna l'elenco |
| Una lettera qualsiasi | Inizia il filtro rapido |
| Esc | Cancella il filtro, annulla la selezione o chiude la finestra |
| Ctrl/⌘ + S (nell'editor) | Salva |
| ← → (nell'anteprima) | Immagine precedente / successiva |

---

## Cosa Filox non fa

Limiti dichiarati della versione 1.0, per sapere subito se fa al caso tuo:

- **Non cambia proprietario e gruppo dei file.** In Linux solo l'amministratore (root) può farlo, e Filox per sicurezza non lavora come root. Proprietario e gruppo vengono solo mostrati; i permessi invece si possono cambiare.
- **Non gestisce gli utenti dall'interfaccia.** Al primo avvio si crea un amministratore. Altri utenti (anche in sola lettura) si aggiungono modificando `fm-config.php` (vedi [Configurazione](#configurazione)). Tutti gli utenti vedono le stesse cartelle autorizzate.
- **Gestisce solo archivi ZIP.** Non crea né estrae RAR, 7Z, TAR o GZ.
- **Non ha un cestino.** L'eliminazione è definitiva (con richiesta di conferma).
- **Non condivide file con link pubblici** e non sincronizza cartelle: è uno strumento di amministrazione, non un cloud personale.
- **Non è un pannello di amministrazione del server:** non gestisce servizi, database, utenti Linux o configurazioni di Apache/Nginx.
- **Lingue:** solo italiano e inglese.
- **Collegamenti simbolici:** vengono mostrati e seguiti solo se portano dentro le cartelle autorizzate. Non vengono copiati, duplicati né inseriti negli archivi ZIP, e quelli contenuti in uno ZIP vengono ignorati.
- **L'editor colorato richiede internet sul computer da cui usi Filox** (vedi [Domande frequenti](#domande-frequenti)). Senza connessione si apre un editor semplice, che funziona comunque.
- **Miniature:** vengono create per JPEG, PNG, GIF e WebP fino a 30 MB e 25 megapixel, e richiedono l'estensione PHP `gd`. Senza `gd` si vedono comunque le immagini fino a 3 MB; per le altre compare l'icona.
- **Limiti di prestazioni:** l'editor apre file fino a 5 MB (configurabile); un elenco mostra al massimo 20.000 elementi per cartella; la ricerca si ferma a 500 risultati o dopo 25 secondi; la ricerca nel contenuto riguarda i file di testo fino a 2 MB; i preferiti sono al massimo 50.
- **Il trascinamento interno** non funziona su telefoni e tablet (si usano Copia/Taglia/Incolla o "Sposta").
- **Non attiva HTTPS da solo:** la connessione cifrata va configurata sul server web.

---

## Sicurezza

La sicurezza è stata un requisito di progetto, non un'aggiunta.

**Accesso**
- Accesso obbligatorio con nome utente e password; nessuna password predefinita (si crea al primo avvio).
- Password salvate con hashing sicuro (`password_hash`, bcrypt).
- Blocco temporaneo dopo 5 tentativi sbagliati (15 minuti, configurabile).
- Sessione chiusa dopo 30 minuti di inattività (configurabile). Cookie di sessione `HttpOnly` e `SameSite=Strict`, e `Secure` sotto HTTPS.
- Cambiando la password, le altre sessioni aperte vengono chiuse.
- Protezione CSRF su tutte le operazioni.
- Possibilità di limitare l'accesso a determinati indirizzi IP o reti (es. solo LAN o VPN).

**Cartelle**
- Filox lavora solo dentro le **cartelle autorizzate**. Ogni percorso viene verificato sul disco reale: non si esce né con `../` né con collegamenti simbolici. Lo stesso controllo vale per i preferiti.
- La cartella di Filox stessa è nascosta e protetta: il programma non può modificarla o cancellarla, e i file di configurazione non sono leggibili dal browser.
- Il programma non esegue comandi di sistema: usa solo funzioni PHP.

**Archivi ZIP**
- Gli archivi con percorsi pericolosi (`../`, percorsi assoluti, percorsi tipo `C:\`) vengono **rifiutati per intero** (protezione "ZIP Slip").
- I collegamenti simbolici contenuti negli archivi vengono ignorati.
- L'estrazione non scrive mai attraverso collegamenti già presenti sul disco che portano fuori dalle cartelle autorizzate.
- Ogni file estratto viene verificato (dimensione e CRC): i dati danneggiati vengono scartati.
- Prima di estrarre viene controllato lo spazio libero sul disco.

**Browser**
- Intestazioni di sicurezza (Content-Security-Policy, X-Frame-Options, nosniff).
- Le anteprime di file HTML o SVG vengono mostrate come testo o in modalità isolata: il codice contenuto nei file non viene eseguito.

**Consigli d'uso**
- Usa Filox solo in rete locale o tramite VPN, oppure proteggilo con HTTPS se è raggiungibile da internet.
- Limita l'accesso con `allowed_ips` o con le regole del server web.
- Scegli una password robusta.
- Imposta come cartella autorizzata solo ciò che serve (es. `/var/www`, non `/`).

---

## Requisiti

- **Linux** con server web **Apache** o **Nginx**.
- **PHP 8.1 o superiore** (provato con PHP 8.3 e 8.4).
- Estensioni PHP:
  - `mbstring`: obbligatoria;
  - `zip`: necessaria per le funzioni ZIP;
  - `gd`: facoltativa, serve per le miniature della vista a griglia;
  - `fileinfo` e `posix`: consigliate (riconoscimento dei tipi di file, nomi di proprietario e gruppo). Di solito sono già incluse in PHP.
- Nessun database, nessun Node.js, nessun Composer.
- Un browser moderno (Chrome, Edge, Firefox, Safari).

**Distribuzioni:** Filox non dipende dalla distribuzione. È stato installato e collaudato su **Debian 13 con Apache e PHP 8.4**. Le istruzioni per le altre distribuzioni seguono le procedure standard di ciascuna.

---

## Installazione

Filox è un solo file: `index.php`. Scaricalo dalla pagina **[Releases](../../releases)** e mettilo in una cartella dedicata del server web.

### Debian / Ubuntu / Linux Mint (Apache)

```bash
sudo apt install apache2 php libapache2-mod-php php-zip php-mbstring php-gd
sudo mkdir -p /var/www/html/filemanager
sudo cp index.php /var/www/html/filemanager/
sudo chown -R www-data:www-data /var/www
sudo systemctl restart apache2
```

Apri **`http://indirizzo-del-server/filemanager/`**. Alla prima apertura crei l'amministratore e scegli la cartella da gestire (proposta: `/var/www`).

> **Perché `chown`?** Filox lavora con l'utente del server web (`www-data` su Debian/Ubuntu). Per poter modificare i file, quell'utente deve esserne il proprietario. Su Debian `/var/www` appartiene a root, quindi senza questo comando Filox potrebbe solo leggere.

### Fedora / Rocky Linux / AlmaLinux

```bash
sudo dnf install httpd php php-pecl-zip php-mbstring php-gd
sudo mkdir -p /var/www/html/filemanager
sudo cp index.php /var/www/html/filemanager/
sudo chown -R apache:apache /var/www
# SELinux: permette al server web di scrivere in /var/www
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www(/.*)?"
sudo restorecon -R /var/www
sudo systemctl enable --now httpd
```

> Su queste distribuzioni **SELinux** blocca le scritture del server web anche con i permessi corretti: i due comandi `semanage` e `restorecon` sono necessari.

### Arch Linux

Installa `apache`, `php` e `php-apache` (oppure `php-fpm`), più `php-gd` per le miniature. In `/etc/php/php.ini` attiva le righe `extension=zip` e `extension=gd`, copia il file come sopra e assegna la cartella all'utente `http`.

### openSUSE

```bash
sudo zypper install apache2 apache2-mod_php8 php8-zip php8-mbstring php8-fileinfo php8-posix php8-gd
```

Copia il file come sopra e assegna la cartella all'utente `wwwrun`.

### Nginx (con PHP-FPM)

Nel blocco `server` del sito:

```nginx
client_max_body_size 20m;   # i blocchi di caricamento arrivano fino a 8 MB

location /filemanager/ {
    index index.php;
}
location ~ \.php$ {
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;   # adatta alla tua versione di PHP
}
```

### Limitare l'accesso alla rete locale (Apache)

```apache
<Directory /var/www/html/filemanager>
    Require ip 192.168.1.0/24
</Directory>
```

---

## Configurazione

Le preferenze personali (lingua, tema, fuso orario, vista, preferiti…) si cambiano dall'interfaccia, in **Impostazioni**. Questa sezione riguarda invece le impostazioni generali del server.

Al primo avvio Filox crea il file **`fm-config.php`** accanto a `index.php` (permessi 600, non leggibile dal browser). Le voci principali si possono modificare a mano:

| Voce | Significato | Predefinito |
|---|---|---|
| `roots` | Cartelle autorizzate, ciascuna con un nome: `['www' => '/var/www']`. Con più cartelle compaiono tutte nell'albero. | quella scelta al primo avvio |
| `allowed_ips` | IP o reti ammesse, es. `['192.168.1.0/24', '10.8.0.0/24']`. Vuoto = tutti. | `[]` |
| `session_timeout` | Secondi di inattività prima della disconnessione. | `1800` (30 min) |
| `max_login_attempts` | Tentativi sbagliati prima del blocco. | `5` |
| `lockout_minutes` | Durata del blocco. | `15` |
| `upload_max_mb` | Dimensione massima di un file caricato (0 = nessun limite). | `0` |
| `upload_blocked_ext` | Estensioni vietate in caricamento, es. `['exe', 'sh']`. | `[]` |
| `editor_max_mb` | Dimensione massima dei file aperti nell'editor. | `5` |
| `timezone` | Fuso orario del server (usato per i nomi automatici degli archivi e indicato nelle Impostazioni). Le date dei file vengono mostrate nel fuso scelto da ogni utente. | `Europe/Rome` |

**Esempio con due cartelle e accesso solo dalla LAN:**

```php
'roots' => [
    'siti' => '/var/www',
    'dati' => '/srv/dati',
],
'allowed_ips' => ['192.168.1.0/24'],
```

**Aggiungere un utente in sola lettura:** genera l'hash della password con

```bash
php -r 'echo password_hash("LaPasswordScelta", PASSWORD_DEFAULT), PHP_EOL;'
```

e aggiungilo in `users`:

```php
'users' => [
    'admin'    => ['hash' => '...', 'readonly' => false, 'prefs' => [...]],
    'consulta' => ['hash' => '$2y$10$...', 'readonly' => true],
],
```

La voce `prefs` contiene le preferenze personali dell'utente e viene scritta da Filox quando si salvano le Impostazioni: non serve compilarla a mano.

---

## Aggiornamento e disinstallazione

- **Aggiornare:** sostituisci `index.php` con la nuova versione. Utenti, impostazioni e preferenze restano in `fm-config.php`.
- **Disinstallare:** elimina la cartella di Filox (es. `/var/www/html/filemanager`). I tuoi file non vengono toccati.
- **Password dimenticata:** elimina `fm-config.php` e riapri la pagina: ripartirà la prima configurazione.

---

## Domande frequenti

**Non vedo la cartella `filemanager` nell'elenco.**
È normale: Filox nasconde e protegge la propria cartella, così non puoi cancellarlo per sbaglio. Sul server la trovi in `/var/www/html/filemanager`.

**Non vedo i file che iniziano con il punto, come `.htaccess`.**
Sono nascosti nelle Impostazioni: attiva "File nascosti". La barra di stato in basso indica quanti elementi sono nascosti.

**Non riesco a modificare o caricare file: "Permessi insufficienti".**
I file appartengono a un utente diverso da quello del server web. Su Debian/Ubuntu: `sudo chown -R www-data:www-data /var/www`. Su Fedora/Rocky/Alma controlla anche SELinux (vedi [Installazione](#installazione)).

**Alla prima apertura dice che la cartella non è scrivibile.**
Filox deve poter salvare `fm-config.php` accanto a sé: `sudo chown www-data /var/www/html/filemanager`.

**Il browser scarica il file o mostra il codice invece della pagina.**
Il server web non sta eseguendo PHP. Controlla che il modulo PHP (o PHP-FPM) sia installato e attivo, poi riavvia il server web.

**Nella vista a griglia non vedo le miniature delle foto.**
Installa l'estensione `gd` (Debian/Ubuntu: `sudo apt install php-gd && sudo systemctl restart apache2`).

**Le date dei file hanno un'ora sbagliata.**
Scegli il fuso orario giusto in Impostazioni → Fuso orario. Per impostazione predefinita viene usato quello del computer da cui apri Filox.

**L'interfaccia è in inglese ma la voglio in italiano (o viceversa).**
Cambiala in Impostazioni → Lingua, oppure con i link in fondo alla pagina di accesso. Con "Automatica" Filox usa l'italiano se è la prima lingua del browser, altrimenti l'inglese.

**L'editor è in bianco e nero, senza colori.**
L'editor con evidenziazione (Ace) viene scaricato dal browser da `cdnjs.cloudflare.com`. Se il computer da cui usi Filox non ha internet, si apre l'editor semplice, che funziona e salva normalmente.

**Il caricamento si interrompe con "blocco troppo grande".**
Filox adatta da solo la dimensione dei blocchi ai limiti di PHP, ma il server web può avere un limite più basso. Con Nginx aumenta `client_max_body_size` (es. `20m`); con Apache controlla che `LimitRequestBody`, se impostato, non sia inferiore a 10 MB.

**"Copia percorso" non copia niente.**
Alcuni browser permettono l'accesso agli appunti solo con HTTPS. Filox usa un metodo alternativo che funziona quasi sempre; se non funziona, il percorso completo è comunque visibile nelle Proprietà.

**La sessione scade mentre lavoro nell'editor.**
Finché l'editor è aperto, Filox mantiene attiva la sessione. Se scade comunque (es. dopo una lunga pausa), copia il testo non salvato prima di accedere di nuovo. Il tempo si regola con `session_timeout`.

**Posso usarlo su un hosting condiviso?**
Sì, se l'hosting offre PHP 8.1+ con l'estensione zip. Lavorerà con l'utente e i limiti che l'hosting assegna a PHP.

---

## Sostieni Filox

Filox è gratuito e lo resterà. Se ti è utile e vuoi contribuire al suo sviluppo, puoi fare una donazione nel modo che preferisci:

- **GitHub Sponsors:** [github.com/sponsors/NunzioG72](https://github.com/sponsors/NunzioG72)
- **Ko-fi:** [ko-fi.com/nunziog72](https://ko-fi.com/nunziog72)
- **PayPal:** [paypal.me/NunzioG72](https://paypal.me/NunzioG72)

Ogni contributo mi aiuta a dedicare tempo a correzioni e nuove funzioni. Puoi aiutare anche senza spendere: metti una ⭐ al progetto, segnala problemi o idee nelle [Issues](../../issues) e fallo conoscere a chi potrebbe servire.

---

## Autore, licenza e crediti

### Autore e trasparenza

Filox File Manager è stato ideato, specificato e collaudato da **Nunzio Grieco**. Il codice è stato scritto con l'assistenza di un sistema di intelligenza artificiale (**Claude**, di Anthropic), sulla base dei requisiti, delle scelte e delle verifiche dell'autore.

Copyright © 2026 Nunzio Grieco — https://nunziogrieco.it

### Licenza

Filox è **software libero**, distribuito con licenza **GNU General Public License versione 3** o (a tua scelta) successiva. Puoi usarlo, studiarlo, modificarlo e ridistribuirlo gratuitamente, anche in ambito aziendale. Se ne distribuisci versioni modificate, anche queste devono restare sotto GPL v3 e includere il codice sorgente.

Il programma è fornito **"così com'è", senza alcuna garanzia**, nemmeno implicita di commerciabilità o idoneità a uno scopo particolare. Il testo completo è nel file [LICENSE](LICENSE).

### Componenti di terzi

- **Ace** (editor di codice) — https://ace.c9.io — Copyright © 2010 Ajax.org B.V., licenza BSD. Non è incluso nel file di Filox: il browser lo carica da cdnjs.cloudflare.com quando si apre l'editor.

Tutti gli altri componenti (interfaccia, icone, traduzioni, logica) fanno parte del file `index.php` di Filox.

### Segnalazioni

Hai trovato un problema o hai un'idea? Apri una segnalazione nella sezione **[Issues](../../issues)** del progetto.
