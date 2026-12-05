# Área de Apresentações — www.marcuslemos.com/apresentacoes

Ferramenta para disponibilizar arquivos de apresentação a clientes, com acesso
restrito por evento e expiração automática às 23h59 do dia do evento. Cada área
pode usar um de dois modos de acesso:

- **Link + PIN (padrão):** o cliente recebe um link e um PIN de 4 a 8 dígitos,
  abre e baixa — sem criar conta. Mais simples para quem recebe.
- **E-mail + senha + código (2 fatores):** o cliente entra com e-mail e senha e
  confirma com um código enviado ao e-mail. Use quando quiser verificação por
  e-mail.

- **Clientes:** `https://www.marcuslemos.com/apresentacoes/`
- **Seu painel:** `https://www.marcuslemos.com/apresentacoes/admin/`

Usa o `site.css`, as fontes e o favicon que já estão na raiz do site, então a
identidade visual é a mesma do www.marcuslemos.com. Não precisa de banco de dados.

## Instalação na HostGator

1. Abra o **cPanel → Gerenciador de Arquivos → public_html** (a mesma pasta onde
   estão `index.html` e `site.css`).
2. Envie o arquivo `apresentacoes.zip` e use **Extrair**. Deve ficar
   `public_html/apresentacoes/` com `index.php`, `admin/`, `dados/` etc.
   Ative "Mostrar arquivos ocultos" e confira se `.htaccess` e `.user.ini` vieram.
3. **Crie o remetente dos códigos:** cPanel → **Contas de e-mail** → criar
   `nao-responda@marcuslemos.com` (só precisa existir; pode usar outro e alterar
   `EMAIL_REMETENTE` em `config.php`).
4. Confira em cPanel → **Selecionar versão do PHP** (ou MultiPHP Manager) que o
   site usa PHP 7.4 ou mais novo (de preferência 8.x), com as extensões `zip`,
   `fileinfo` e `mbstring` ativas.
5. Acesse `www.marcuslemos.com/apresentacoes/admin/`, crie a senha do painel e
   confirme com o código que chega em **falecomigo@marcuslemos.com**.
   Faça isso logo após enviar os arquivos.

### Arquivos grandes (1 GB ou mais)

O painel envia os arquivos **em pedaços pequenos** (envio em partes). Por isso
o tamanho do arquivo **não depende** do limite de upload do servidor: dá para
enviar uma PPT de 1 GB ou mais mesmo com o limite padrão da HostGator, e o
envio **continua sozinho** se a conexão oscilar no meio. O limite por arquivo é
de 5 GB (ajustável em `TAMANHO_MAXIMO_ARQUIVO`, no `config.php`).

Não é preciso mexer no `upload_max_filesize`. Só não feche a aba durante o envio.

**Alternativa por FTP / Gerenciador de Arquivos** (útil quando um computador
bloqueia envios pelo navegador — veja abaixo): coloque o arquivo na pasta
`apresentacoes/dados/entrada/` pelo cPanel → Gerenciador de Arquivos, ou por um
programa de FTP. Depois, no painel, abra a área, vá em *Arquivos → Enviar pelo
Gerenciador de Arquivos ou FTP* e clique em **Adicionar a esta área**.

### Se o seu computador (ex.: do trabalho) bloqueia uploads

Computadores corporativos às vezes impedem o envio de arquivos pelo navegador.
Opções, da mais simples à mais técnica:

1. **Envie de outro aparelho / rede.** Pelo celular (usando 4G/5G, fora do
   Wi-Fi da empresa) ou de casa, o painel funciona igual. É o caminho mais
   garantido.
2. **Gerenciador de Arquivos do cPanel.** Entre no cPanel da HostGator pelo
   navegador, abra o Gerenciador de Arquivos e envie o arquivo para
   `public_html/apresentacoes/dados/entrada/`. Depois adicione-o pelo painel
   (passo acima). Como é o site da hospedagem (e não um site "de fora"), muitos
   bloqueios corporativos deixam passar — mas não todos.
3. **Programa de FTP** (FileZilla, por exemplo), se a empresa permitir, para a
   mesma pasta `dados/entrada/`.

4. **Link de envio protegido** (abaixo) — uma página só para enviar arquivos,
   sem precisar entrar no painel.

### Link de envio protegido

Na página de uma área, em **"Link de envio protegido"**, crie um link com um
**PIN** (4 a 8 dígitos) e uma validade. O link abre uma página simples
(`/apresentacoes/enviar.php?t=...`) onde, após digitar o PIN, dá para enviar
arquivos direto para aquela área — do celular, de casa ou de qualquer lugar,
sem a senha do painel. Útil quando o computador do trabalho bloqueia uploads.

- Guarde o PIN: ele aparece só na hora de criar. Para trocá-lo, gere um novo.
- Use o botão **Copiar** para enviar o link a você mesmo (ou a quem for subir
  os arquivos). Combine o PIN por outro canal.
- O link usa o mesmo envio em partes, então aceita arquivos grandes e se
  recupera de quedas de conexão.
- **Revogar link** desativa o endereço na hora.

### Recomendado: e-mails fora do spam

Em cPanel → **Email Deliverability**, deixe SPF e DKIM do domínio como "Válido".
Isso faz os códigos de verificação chegarem na caixa de entrada.

### Opcional: dados fora do public_html (mais seguro)

A pasta `dados/` (logos, arquivos e cadastro) já é bloqueada pelo `.htaccess`.
Para isolar ainda mais, crie `/home/SEU_USUARIO/apresentacoes-dados`, mova o
conteúdo de `dados/` para lá e altere `DADOS_DIR` em `config.php`.

## Compartilhamento rápido (enviar sem criar login)

Menu **Compartilhar** → *Novo compartilhamento*. Dê um nome (só para você),
defina **PIN** (opcional) e **validade** (ou marque "sem prazo"), suba os
arquivos e copie o **link** (`/apresentacoes/baixar-rapido.php?t=...`). Mande o
link (e o PIN, por outro canal) para a pessoa — ela só abre e baixa, **sem
usuário nem senha**. Dá para *desativar* ou *excluir* o link quando quiser.

Use isto quando não precisa de uma área completa de cliente: é só disponibilizar
um ou mais arquivos para alguém baixar.

## Biblioteca de materiais (anexar sem subir de novo)

Menu **Biblioteca**. Guarde ali os arquivos que você reaproveita (mini bio,
deck padrão, vídeos institucionais). Depois, ao montar uma **área de cliente**
ou um **compartilhamento**, use *Anexar da biblioteca* e marque o que quer — uma
**cópia** entra naquele destino. Editar ou remover um material da biblioteca
**não** altera as áreas que já o receberam.

Importante: a biblioteca é só um atalho. Em qualquer área você continua podendo
**subir arquivos novos e avulsos** (upload direto ou por FTP), misturando-os
livremente com os que vieram da biblioteca.

## Como usar

**Nova área (um cliente/evento):** Painel → *+ Nova área* → nome do cliente,
logo, nome do evento, data, local, palestra do catálogo (ou uma variação do
título) e recado opcional. Em **Acesso do cliente**, escolha o modo:
*Link + PIN* (padrão — defina o PIN, ou use *Gerar*) ou
*E-mail + senha + código* (informe e-mail e senha; *Gerar* cria uma senha fácil
de ditar). Depois envie os arquivos (dá para arrastar vários).

**Enviar ao cliente:** a página da área mostra uma *Mensagem para o cliente*
pronta, já no modo escolhido:
- No modo **link + PIN**, a mensagem traz o **link** e o **PIN** (há também um
  botão *Copiar link*).
- No modo **e-mail + senha**, traz o endereço da área, o **e-mail** e a **senha**.

Copie e envie. O PIN (ou a senha) aparece só logo após ser definido; depois,
se precisar, defina um novo na seção *Acesso do cliente* (deixe em branco para
manter o atual). Trocar o PIN ou a senha derruba quem estiver logado com o
anterior.

**Expiração:** por padrão o acesso vale até 23h59 do dia do evento (horário de
Brasília). Depois disso, quem tentar entrar (ou já estiver dentro) vê:
"Este acesso expirou. Entre em contato com falecomigo@marcuslemos.com para mais
informações."

**Reativar ou estender:** na página da área, escolha a nova data em
*Reativar até* / *Estender até*. Também dá para *Desativar acesso agora*.

**Novas palestras, reuniões e treinamentos:** menu *Palestras e treinamentos*.
Cada item tem tipo, título e subtítulo. Numa área específica, use
*Usar uma variação do nome neste evento* para mudar o título só para aquele cliente.

**Acompanhar:** a lista mostra status, número de downloads e o último acesso.
Na área, aparecem os downloads por arquivo e os últimos acessos com IP.

**Ver como o cliente:** botão na página da área (pré-visualização sem login).

**Esqueci a senha do painel:** na tela de entrada, clique em *Esqueci a senha*,
defina uma senha nova e confirme com o código enviado para o e-mail em
`EMAIL_ADMIN` (`config.php`). Não é preciso saber a senha antiga.

### Recuperar o acesso de admin (passo a passo)

1. Abra `www.marcuslemos.com/apresentacoes/admin/` e clique em **Esqueci a senha**.
2. Digite uma **senha nova** (mínimo 10 caracteres) duas vezes e clique em
   *Enviar código*.
3. Pegue o **código de 6 dígitos** enviado para **falecomigo@marcuslemos.com**
   (confira também o spam) e confirme. Pronto, a senha nova passa a valer.

**Se o código por e-mail não chegar:** o mesmo código também é gravado no
arquivo **`apresentacoes/dados/codigo-admin.txt`**. Abra-o pelo cPanel →
Gerenciador de Arquivos (ou por FTP) e use o código mostrado lá. Esse arquivo
fica numa pasta bloqueada para a web; só quem tem cPanel/FTP consegue lê-lo.

**Dicas se a senha "não funciona":**
- Confira se não é o momento de digitar o **código** (6 dígitos), e não a senha.
- Veja o **Caps Lock** e se o celular não colocou maiúscula/espaço automáticos.
- Na criação, a senha precisa ter **10+ caracteres**.

**Reset total (último recurso):** pelo cPanel → Gerenciador de Arquivos, abra
`apresentacoes/dados/base.json`, ache `"admin": { "senha": "..." }` e troque o
valor por `"senha": ""` (aspas vazias). Salve. O painel volta a oferecer
*Primeiro acesso* para você criar a senha de novo (ainda confirmando pelo código,
que estará no e-mail ou no `codigo-admin.txt`).

## Segurança

- Senhas guardadas com `password_hash` (nunca em texto puro).
- Código de 6 dígitos por e-mail, válido por 10 minutos, 5 tentativas.
- Bloqueio de 15 minutos após 5 senhas erradas (por e-mail e por IP).
- Arquivos só são entregues a quem está logado na área certa; ficam gravados
  sem extensão dentro de `dados/`, bloqueada para acesso direto.
- Trocar a senha do cliente derruba quem estiver logado com a senha antiga.
- Páginas marcadas para não aparecer no Google.

## Backup

Baixe a pasta `apresentacoes/dados/` pelo Gerenciador de Arquivos. Ela contém
tudo: cadastro (`base.json`), logos e arquivos.
