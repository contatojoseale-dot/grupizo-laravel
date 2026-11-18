import { createHash } from 'node:crypto';

export const modelOperationKey = (jobId, communityId) => createHash('sha256')
  .update(JSON.stringify(['scheduled-model', jobId, communityId])).digest('hex').slice(0, 32);

/** Same product provider methods, with one durable ledger step per external effect. */
export const scheduledModelSteps = (socket, payload, applyPicture) => ({
  subject: async id => socket.communityUpdateSubject(id, payload.groupName),
  description: async id => socket.groupUpdateDescription(id, payload.description || undefined),
  picture: async id => applyPicture(id, payload.picturePath, payload.pictureSha256),
});

export const restoredModelState = job => {
  if (job.picturePath && !/^[a-f0-9]{64}$/.test(job.pictureSha256 ?? '')) {
    return { ...job, status: 'unconfirmed', nextAttemptAt: null,
      lastError: 'Foto agendada sem identidade imutável: reconciliação manual necessária.' };
  }
  if (job.status !== 'sending' && !(job.status === 'retrying' && Number(job.attempts) > 0)) return job;
  return { ...job, status: 'unconfirmed', nextAttemptAt: null,
    lastError: 'Atualização interrompida: consulte as evidências antes de executar novas etapas.' };
};
