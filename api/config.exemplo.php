<?php
// ARCO · dados da base de dados.
// 1) Criar a base de dados MySQL no painel do alojamento.
// 2) Preencher aqui e gravar este ficheiro com o nome  config.php  (na mesma pasta).
// 3) Abrir https://arcoestudios.pt/api/instalar.php
// O config.php tem a password da base: não o enviar a ninguém nem o pôr no GitHub.
return [
  'db_host'   => 'localhost',
  'db_name'   => '',
  'db_user'   => '',
  'db_pass'   => '',
  'site'      => 'https://arcoestudios.pt',        // endereço do site, sem barra no fim
  'mail_from' => 'noreply@arcoestudios.pt',        // remetente dos convites (convém existir no alojamento)
];
