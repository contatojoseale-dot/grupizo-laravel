import { triggerSchemas } from './triggers.js?v=8';
import { grupizoSchemas } from './grupizo.js?v=7';
import { whatsappSchemas } from './whatsapp.js?v=7';
import { logicSchemas } from './logic.js?v=8';
import { dataSchemas } from './data.js?v=10';
import { integrationSchemas } from './integrations.js?v=7';
import { webhookSchemas } from './webhooks.js?v=1';
import { googleSchemas } from './google.js?v=7';

const schemas = { ...triggerSchemas, ...grupizoSchemas, ...whatsappSchemas, ...logicSchemas, ...dataSchemas, ...integrationSchemas, ...webhookSchemas, ...googleSchemas };
export const schemaFor = (type) => schemas[type] || [];
