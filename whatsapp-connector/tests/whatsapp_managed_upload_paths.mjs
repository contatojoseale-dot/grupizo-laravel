import assert from 'node:assert/strict';
import { resolve } from 'node:path';

process.env.WHATSAPP_CONNECTOR_API_TOKEN = 'fixture-token-for-offline-unit-test-only';
process.env.WHATSAPP_APP_STORAGE_ROOT = resolve('php-storage-fixture');
const { campaignCommunityUploadDirectory, connectorStorageDirectory, applicationStorageDirectory } = await import('../src/connector/config.mjs');
const { managedUploadPath } = await import('../src/connector/media.mjs');
const relative = 'app/managed-media/campaign-community-uploads/cover.jpg';
assert.equal(managedUploadPath(campaignCommunityUploadDirectory, resolve(applicationStorageDirectory, relative), 'invalid'), resolve(connectorStorageDirectory, relative));
assert.throws(() => managedUploadPath(campaignCommunityUploadDirectory, resolve(applicationStorageDirectory, 'app/managed-media/unrelated/cover.jpg'), 'invalid'), { statusCode: 422 });
const { scheduleCommunityModelUpdate } = await import('../src/connector/model-updates.mjs');
const { whatsappOperationErrorResponse } = await import('../src/infrastructure/whatsapp-operation-queue.mjs');
await assert.rejects(scheduleCommunityModelUpdate('offline-fixture', { targets: [] }), (error) => {
  const response = whatsappOperationErrorResponse(error);
  return response.statusCode === 422 && response.body.code === 'MODEL_REJECTED_BEFORE_RESERVATION';
});
