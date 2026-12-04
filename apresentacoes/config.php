<?php
/*
 * Configuração da Área de Apresentações — www.marcuslemos.com/apresentacoes
 * Edite apenas os valores entre aspas, se precisar.
 */

// Fuso horário usado para a expiração (23h59 do dia do evento).
const FUSO = 'America/Sao_Paulo';

// E-mail que recebe os códigos de acesso do painel do administrador (você).
const EMAIL_ADMIN = 'falecomigo@marcuslemos.com';

// E-mail exibido aos clientes quando o acesso expira.
const EMAIL_CONTATO = 'falecomigo@marcuslemos.com';

// Remetente dos códigos de verificação. Precisa ser um e-mail do domínio
// marcuslemos.com (crie-o no cPanel > Contas de e-mail, se ainda não existir).
const EMAIL_REMETENTE = 'nao-responda@marcuslemos.com';
const NOME_REMETENTE  = 'Marcus Lemos';

// Pasta onde ficam os dados, logos e apresentações.
// Por padrão fica dentro desta pasta, protegida pelo .htaccess.
// Mais seguro: mover para fora do public_html, por exemplo
// '/home/SEU_USUARIO_CPANEL/apresentacoes-dados'.
define('DADOS_DIR', __DIR__ . '/dados');

// Código de verificação (2 fatores)
const CODIGO_VALIDADE_MIN = 10;   // minutos
const CODIGO_TENTATIVAS   = 5;    // tentativas por código

// Proteção contra tentativas de senha
const LOGIN_MAX_FALHAS   = 5;     // falhas seguidas...
const LOGIN_BLOQUEIO_MIN = 15;    // ...bloqueiam por estes minutos

// Sessão do cliente expira após este tempo sem atividade
const SESSAO_INATIVA_MIN = 60;

// Tamanho máximo de cada arquivo enviado pelo painel (enviado em partes,
// então não depende do limite de upload do PHP). Padrão: 5 GB.
const TAMANHO_MAXIMO_ARQUIVO = 5 * 1024 * 1024 * 1024;

// O botão "Baixar todos (ZIP)" só aparece se a soma dos arquivos for até este valor
// (o ZIP é montado no servidor e ocupa espaço temporário). Padrão: 500 MB.
const ZIP_MAXIMO = 500 * 1024 * 1024;

// Validade padrão (em dias) de um link de envio protegido, ao criar ou renovar.
const LINK_VALIDADE_DIAS = 14;

// Tipos de arquivo aceitos para os materiais
const EXTENSOES_PERMITIDAS = ['pdf','ppt','pptx','pps','ppsx','key','doc','docx','xls','xlsx',
    'odp','odt','zip','mp4','mov','m4v','mp3','wav','jpg','jpeg','png','gif','webp','txt'];
