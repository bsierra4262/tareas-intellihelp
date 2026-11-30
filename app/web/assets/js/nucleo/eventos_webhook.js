// Eventos que un webhook puede pedir o excluir. Espejo de EVENTOS_WEBHOOK (app/web/app/eventos.php): el servidor descarta
// en silencio los nombres que no conoce, así que la interfaz sólo deja elegir de esta lista (test/js/perfil.test.js la compara).
export const EVENTOS_WEBHOOK = [
  'actionCreate', 'attachmentCreate', 'attachmentUpdate', 'attachmentDelete', 'backgroundImageCreate',
  'backgroundImageDelete', 'baseCustomFieldGroupCreate', 'baseCustomFieldGroupUpdate', 'baseCustomFieldGroupDelete',
  'boardCreate', 'boardUpdate', 'boardDelete', 'boardMembershipCreate', 'boardMembershipUpdate',
  'boardMembershipDelete', 'cardCreate', 'cardUpdate', 'cardDelete', 'cardLabelCreate', 'cardLabelDelete',
  'cardMembershipCreate', 'cardMembershipDelete', 'commentCreate', 'commentUpdate', 'commentDelete', 'configUpdate',
  'customFieldCreate', 'customFieldUpdate', 'customFieldDelete', 'customFieldGroupCreate', 'customFieldGroupUpdate',
  'customFieldGroupDelete', 'customFieldValueUpdate', 'customFieldValueDelete', 'labelCreate', 'labelUpdate',
  'labelDelete', 'listCreate', 'listUpdate', 'listClear', 'listDelete', 'notificationCreate', 'notificationUpdate',
  'notificationServiceCreate', 'notificationServiceUpdate', 'notificationServiceDelete', 'projectCreate',
  'projectUpdate', 'projectDelete', 'projectManagerCreate', 'projectManagerDelete', 'taskCreate', 'taskUpdate',
  'taskDelete', 'taskListCreate', 'taskListUpdate', 'taskListDelete', 'userCreate', 'userUpdate', 'userDelete',
  'webhookCreate', 'webhookUpdate', 'webhookDelete',
];
