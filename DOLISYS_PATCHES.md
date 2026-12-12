# Fila de patches Dolisys (branch `dolisys`)

Este branch = SellYourSaas upstream (DoliCloud) + o **mínimo** de alterações Dolisys.
A lógica de negócio Dolisys vive no módulo privado `dolisyssaas` e não aqui. Este repositório é público.

Regras:
- Só entra aqui o que não pode ser feito por hook, trigger, `PHPMETHOD`, constante ou módulo.
- Um commit por patch, com o motivo. Sempre que possível, proposto como pull request ao upstream.
- A produção instala **tags** deste branch (`dolisys-AAAA.MM.N`), nunca `git pull` direto.

| Patch | Ficheiros | Motivo | Destino |
|---|---|---|---|
| Marca no myaccount | myaccount/index.php, myaccount/styles.css.php, img/dolisys.png, myaccount/img/dolisys.png | Logo e cor Dolisys | Passar para `SELLYOURSAAS_LOGO_*` / `SELLYOURSAAS_CSS` e retirar |
| pt_PT | langs/pt_PT/sellyoursaas.lang | Terminologia "portal do cliente" | Pull request de tradução ao upstream ou idioma do módulo |
| Faturas de outros contratos no myaccount *(proposto, ainda nao em producao)* | myaccount/index.php | Constante oculta `SELLYOURSAAS_EXTRA_DEPLOYMENT_STATUS_FOR_BILLING`: estados extra cujos contratos aparecem **so** na pagina de faturacao (ex.: `external`, servicos geridos pelo modulo dolisyssaas) | Generico, candidato a pull request upstream |
| Hook `printMoreInstancesContent` *(proposto, ainda nao em producao)* | myaccount/tpl/instances.tpl.php | Contexto `sellyoursaas-myaccountinstances`: modulos externos acrescentam conteudo depois da lista de instancias (bloco "Outros servicos" do dolisyssaas) | Generico, candidato a pull request upstream |
| Hook `printMoreBillingContent` *(proposto, ainda nao em producao)* | myaccount/tpl/billing.tpl.php | Ponto de extensao generico depois da lista de faturas: permite a um modulo externo mostrar outras formas de pagamento | Propor o hook ao upstream |
| Hook `printMoreDashboardContent` e faturas no painel *(proposto, ainda nao em producao)* | myaccount/index.php, myaccount/tpl/dashboard.tpl.php | Modulos externos mostram os seus servicos no painel inicial; contratos da constante `SELLYOURSAAS_EXTRA_DEPLOYMENT_STATUS_FOR_BILLING` contam nas faturas por pagar, sem entrar na lista de instancias | Propor o hook ao upstream |
| Hook `printSupportContent` | myaccount/tpl/support.tpl.php | Um módulo pode substituir a página Suporte; sem módulo, a página não muda | Pull request ao upstream |
| Chave SSH no deployall | scripts/action_deploy_undeploy.sh | Backups das instâncias a partir do master | Avaliar `SELLYOURSAAS_PUBLIC_KEY` + `recreateauthorizedkeys` |
| Hook `printMoreInstanceResources` | myaccount/tpl/instances.tpl.php | Contexto `sellyoursaas-myaccountinstances`: modulos externos acrescentam caixas no separador "Recursos e opcoes" de cada instancia (servicos incluidos no plano, ex.: Email marketing do dolisyssaas) | Generico, candidato a pull request upstream |
| Valor das faturas na moeda da fatura | myaccount/tpl/billing.tpl.php | Com o modulo de multimoeda, uma fatura emitida noutra moeda (ex.: dobras) mostra o valor nessa moeda e, por baixo, o valor na moeda da empresa. Sem multimoeda ou com faturas na moeda da empresa, nada muda | Generico, candidato a pull request upstream |
| Hook `printCustomModeContent` | myaccount/index.php | Contexto `sellyoursaas-myaccountcustommode`: um `?mode=` que o SellYourSaas nao conhece pode ser desenhado por um modulo externo (painel de revenda do dolisyssaas). Sem modulo, a pagina fica como antes (vazia) | Generico, candidato a pull request upstream |
| Utilizadores da instância numa classe | class/sellyoursaasinstanceusers.class.php, backoffice/instance_users.php | A lista, o utilizador de suporte (com data de fim de validade opcional), ativar/desativar e repor senha saem da página para `SellYourSaasInstanceUsers`: a página, uma tarefa agendada (apagar o utilizador de suporte quando expira) e outros ecrãs usam a mesma lógica. Segurança: a senha reposta deixa de ficar em claro na instância (só o hash; num modelo `sqlpasswordreset` que já grava o hash, `__NEWUSERPASSWORD__` vai vazio), o hash do GLPI calcula-se em PHP (a senha não entra no SQL nem no registo), o utilizador de suporte já não guarda uma `api_key` derivada da senha e, se o prazo não se puder gravar, é apagado | Pull request ao upstream |
| Páginas públicas do myaccount sem versão | myaccount/mainmyaccount.inc.php, myaccount/tpl/loginmyaccount.tpl.php, myaccount/tpl/passwordforgotten.tpl.php, myaccount/index.php, myaccount/register.php, myaccount/register_instance.php | O título da entrada deixa de mostrar a versão (`Login @ x.y.z`), o `?version=` dos CSS/JS passa a um carimbo opaco que muda com a versão (`sellyoursaasGetAssetVersion()`) e sai a meta `author`. O favicon sai de `sellyoursaasGetFaviconUrl()`: constante opcional `SELLYOURSAAS_MYACCOUNT_FAVICON_URL` (URL absoluto, caminho relativo à raiz do myaccount ou nome em `img/`), senão `MAIN_FAVICON_URL`, como antes. Sem a constante nova, o favicon fica como antes | Genérico, candidato a pull request upstream |

Base: `7e230b3c` (versão instalada em 24/10/2026). Tag inicial: `dolisys-2026.10.0`, idêntica ao código em produção nos dois servidores.
