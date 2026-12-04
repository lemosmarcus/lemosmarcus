# Área de Apresentações — www.marcuslemos.com/apresentacoes

Ferramenta para disponibilizar arquivos de apresentação a clientes, com acesso
restrito por evento, e-mail + senha, código de verificação por e-mail (2 fatores)
e expiração automática às 23h59 do dia do evento.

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

### Limite de tamanho dos arquivos

O `.user.ini` pede até 512 MB por envio. Se o painel mostrar um limite menor
(aparece na caixa de envio), ajuste em cPanel → **MultiPHP INI Editor**:
`upload_max_filesize = 512M`, `post_max_size = 520M`, `max_execution_time = 600`.
Para arquivos muito grandes, envie um por vez.

### Recomendado: e-mails fora do spam

Em cPanel → **Email Deliverability**, deixe SPF e DKIM do domínio como "Válido".
Isso faz os códigos de verificação chegarem na caixa de entrada.

### Opcional: dados fora do public_html (mais seguro)

A pasta `dados/` (logos, arquivos e cadastro) já é bloqueada pelo `.htaccess`.
Para isolar ainda mais, crie `/home/SEU_USUARIO/apresentacoes-dados`, mova o
conteúdo de `dados/` para lá e altere `DADOS_DIR` em `config.php`.

## Como usar

**Nova área (um cliente/evento):** Painel → *+ Nova área* → nome do cliente,
logo, nome do evento, data, local, palestra do catálogo (ou uma variação do
título), recado opcional, e-mail e senha do cliente (*Gerar* cria uma senha
fácil de ditar). Depois envie os arquivos (dá para arrastar vários).

**Enviar ao cliente:** a página da área mostra uma *Mensagem para o cliente*
pronta (endereço, e-mail, senha e validade). Copie e envie. A senha aparece
só logo após ser definida; depois, se precisar, defina uma nova.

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

**Esqueci a senha do painel:** na tela de entrada, *Esqueci a senha*; o código
vai para o e-mail definido em `EMAIL_ADMIN` no `config.php`.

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
