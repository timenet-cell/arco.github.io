# ARCO – Collectivo Criativo · site

Site estático + API em PHP/MySQL, tudo no alojamento de `arcoestudios.pt`. Precisa de PHP 7.4+ e MySQL/MariaDB.

- Site: `index.html`, `artistas.html`, `artista.html?a=<slug>`, `agenda.html`, `social.html`, `contacto.html`
- Admin: `admin/` · papéis **gestor** (tudo) e **artista** (só o seu presskit e as suas datas), máx. 10 utilizadores
- `api/` — `index.php` (pedidos e permissões), `lib.php` (base, sessões, email), `instalar.php` (instalação e recuperação do gestor)
- `arco-api.js` — ligação do site e da admin à API · `arco.js` — preenche o site. **Reserva:** se a API não responder em 8 s, fica o conteúdo embutido no HTML.
- `ficheiros/` — fotos e documentos enviados pela admin

## Instalar

1. Criar a base de dados MySQL no painel do alojamento.
2. Carregar os ficheiros para a pasta pública (incluindo os `.htaccess` de `api/` e `ficheiros/`).
3. Se o `wp-config.php` do WordPress anterior ainda estiver na pasta, saltar este passo: o instalador lê-o. Senão, copiar `api/config.exemplo.php` para `api/config.php` e preencher. **Nunca pôr o `config.php` no GitHub.**
4. Abrir `/api/instalar.php`, criar o gestor e entrar em `/admin/`.

Perdeu-se a password do gestor: abrir outra vez `/api/instalar.php` (pede a password da base de dados).

## Actualizar

Carregar os ficheiros novos por cima. Não apagar `api/config.php` nem `ficheiros/`.
Cópias de segurança: a base de dados **e** a pasta `ficheiros/`.
