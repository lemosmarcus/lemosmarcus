# CRM Marcus Lemos

CRM em PHP para rodar na hospedagem compartilhada da HostGator (Plano P) em
`https://www.marcuslemos.com/crm`. A **planilha do Radar no Google Sheets
continua sendo a base principal**: o CRM lê as cinco abas e grava nelas cada
edição, mudança de status, inclusão de lead e envio de e-mail ou WhatsApp.

## O que tem

- **Kanban** por status (arrastar e soltar, também no celular) e **lista** com busca, filtro e seleção em massa.
- **Ficha do lead** com todas as colunas da planilha editáveis (nada se perde), histórico de ações e anotações.
- **Inclusão manual** de leads em qualquer aba.
- **E-mail pelo Gmail**: os modelos A a G e a variação para agências, exatamente como no script de tom de voz, rascunho no Gmail ou envio direto, um a um ou em massa, anexos (PDFs), resposta na mesma conversa para follow-ups e alertas do script (palavras proibidas, tamanho, `[colchetes]` não preenchidos).
- **WhatsApp**: abre a conversa com a mensagem pronta (wa.me), um a um ou em sequência, e registra o envio na planilha.
- **Usuários** com perfis Admin e Comercial, senha forte, bloqueio após tentativas erradas e **verificação em duas etapas por código enviado ao e-mail** do usuário (pelo Gmail conectado), pedida só em dispositivo novo ou a cada 30 dias. App autenticador opcional como plano B.
- **Follow-ups agendados**: na ficha do lead, escolha a data e a hora (atalhos de +3, +7, +10 e +30 dias). Na hora marcada chega um e-mail pelo Gmail conectado com os dados do lead e o link para a ficha; no celular, o app do Gmail mostra a notificação. A página Follow-ups lista atrasados, de hoje e próximos (marcar feito, adiar 1 dia, adicionar ao Google Agenda), o menu mostra quantos estão vencidos e o Kanban marca os cartões com follow-up.
- Status só avança com os envios (um WhatsApp de primeiro contato não faz um lead em follow-up voltar etapa).

## Requisitos

- PHP 8.1 ou superior com `pdo_sqlite`, `curl`, `openssl` e `mbstring` (padrão na HostGator; confira em cPanel > MultiPHP Manager).
- HTTPS ativo.
- Uma conta Google que envia os e-mails e tem permissão de **edição** na planilha do Radar.

## Instalação na HostGator

1. No cPanel, abra o **Gerenciador de Arquivos** e crie a pasta `public_html/crm`.
2. Envie o conteúdo desta pasta `crm/`, incluindo `seed/modelos.json` (modelos de e-mail e WhatsApp) e `seed/ajustes.json` (assinatura). Esses dois ficam fora do Git porque o repositório é público.
3. Acesse `https://www.marcuslemos.com/crm`. O app cria sozinho o `config.php` e a pasta `data/`.
4. Pegue o código de instalação no arquivo `crm/data/setup-token.txt` (pelo Gerenciador de Arquivos) e crie o administrador.
5. Entre com e-mail e senha. Enquanto a conta Google não estiver conectada, só o administrador entra, sem o código por e-mail, para poder conectá-la. Depois disso, todo login em dispositivo novo pede o código enviado por e-mail.

As pastas `app/`, `data/` e `seed/` e o `config.php` ficam bloqueados para acesso pela web (`.htaccess`).
O banco é um arquivo SQLite em `data/crm.sqlite`. Faça backup da pasta `data/` de vez em quando.

## Conectar o Google (uma vez)

1. Em <https://console.cloud.google.com>, crie um projeto (ex.: "CRM Marcus Lemos").
2. Em **APIs e serviços > Biblioteca**, ative a **Google Sheets API** e a **Gmail API**.
3. Em **Tela de consentimento OAuth**:
   - se a conta remetente for do Google Workspace (domínio marcuslemos.com), escolha **Interno**;
   - se for Gmail comum, escolha **Externo**, adicione a conta como usuária e depois clique em **Publicar app** (em "Teste" a autorização expira a cada 7 dias). O Google mostra o aviso "app não verificado" na primeira conexão; é esperado, já que o app é só seu.
4. Em **Credenciais > Criar credenciais > ID do cliente OAuth**, tipo **Aplicativo da Web**, com a URI de redirecionamento autorizada:
   `http://localhost`
5. No CRM, em **Configurações**, cole o Client ID, o Client Secret e o link da planilha, salve e clique em **Conectar conta Google**. Uma aba nova abre no Google.
6. Autorize. O Google leva a aba para `http://localhost/?state=…&code=…` e mostra "não é possível acessar esse site". É esperado. Copie o endereço inteiro dessa aba, cole em **Concluir a conexão** no CRM e clique em **Concluir conexão**.

Por que o localhost: o ModSecurity da HostGator bloqueia (erro 406 "Not Acceptable") requisições com endereços da web nos parâmetros, e o retorno do Google traz vários. Pelo mesmo motivo, o CRM envia os dados dos formulários codificados.

Permissões pedidas: Sheets (ler e editar a planilha), Gmail compose (criar rascunhos e enviar) e Gmail metadata (ler só os cabeçalhos para responder na mesma conversa). O CRM não lê o conteúdo da sua caixa de entrada.

## Lembretes no horário (Cron Job)

No cPanel, em **Avançado > Cron Jobs**, adicione uma tarefa com a configuração "A cada 5 minutos" (`*/5 * * * *`) e o comando mostrado em **Configurações > 7. Lembretes de follow-up** (ele também envia os e-mails agendados), algo como:

    /usr/local/bin/php -q /home/SEU_USUARIO/public_html/crm/cron.php >/dev/null 2>&1

É gratuito no plano. Sem o Cron Job, os lembretes saem quando alguém abre o CRM.

## Ajustes

- **Etapas do Kanban**, abas exibidas, assinatura, expressões a evitar e limites de palavras: Configurações.
- **Anexos** (resumo de uma página, apresentação completa): Configurações > Anexos; depois marque o anexo padrão em cada modelo.
- **Cores**: variáveis no topo de `assets/app.css` (`--navy`, `--accent`).

## Testar localmente (sem Google)

Crie `config.php` com `'mock' => true` e um `data/mock.json` no formato `{"tabs": {"Aba": [[cabeçalhos], [linha], ...]}}`, e rode `php -S localhost:8080`. Os e-mails vão para `data/outbox/`.
