/** Only settings already offered by the campaign community configuration. */
export const normalizeCommunityPermissionState = (value) => {
  if (!value || Object.keys(value).length !== 5 || typeof value.announce !== 'boolean'
    || typeof value.locked !== 'boolean' || !['admin_add', 'all_member_add'].includes(value.memberAddMode)
    || !['on', 'off'].includes(value.joinApproval) || !['admins', 'anyone'].includes(value.groupCreationMode)) {
    throw new Error('Invalid community permission state.');
  }
  return { announce: value.announce, locked: value.locked, memberAddMode: value.memberAddMode,
    joinApproval: value.joinApproval, groupCreationMode: value.groupCreationMode };
};

export const sameCommunityPermissions = (left, right) =>
  JSON.stringify(normalizeCommunityPermissionState(left)) === JSON.stringify(normalizeCommunityPermissionState(right));

// Read raw tags: the SDK's joinApprovalMode boolean loses explicit off attributes.
export const communityPermissionsFromNode = (group, expectedJid) => {
  const id = group?.attrs?.id;
  if (typeof id !== 'string' || (id.includes('@') ? id : `${id}@g.us`) !== expectedJid
    || !Array.isArray(group.content)) throw new Error('Permission metadata identity mismatch.');
  const child = (tag) => group.content.find((node) => node?.tag === tag);
  if (!child('parent')) throw new Error('Community parent required.');
  const approval = child('membership_approval_mode');
  const join = !approval ? 'off' : approval.attrs?.group_join_mode
    ?? (Array.isArray(approval.content) ? approval.content.find((node) => node?.tag === 'community_join')?.attrs?.state
      ?? approval.content.find((node) => node?.tag === 'group_join')?.attrs?.state : null)
    ?? 'on'; // Canonical presence-only representation used by the installed SDK.
  const member = child('member_add_mode');
  const memberMode = member ? Buffer.isBuffer(member.content) ? member.content.toString('utf8') : member.content : 'admin_add';
  // The parent is a container, not a chat. Its absent announcement tag does
  // not mean participants may post in Avisos. Keep the legacy contract field
  // as the fixed product policy; never infer or mutate a child from this read.
  return normalizeCommunityPermissionState({ announce: true, locked: Boolean(child('locked')),
    memberAddMode: memberMode, joinApproval: join,
    groupCreationMode: child('allow_non_admin_sub_group_creation') ? 'anyone' : 'admins' });
};
