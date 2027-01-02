import axios from '@nextcloud/axios'
import { addPasswordConfirmationInterceptors, PwdConfirmationMode } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'

addPasswordConfirmationInterceptors(axios)
// Fragt jedes Mal nach dem Nextcloud-Passwort.
const confirmed = { confirmPassword: PwdConfirmationMode.Strict }

const url = (path) => generateUrl('/apps/rde_nextcloud_administration/api' + path)

export const getSettings = async () => (await axios.get(url('/settings'))).data
export const saveSettings = async (settings) => (await axios.put(url('/settings'), settings)).data
export const searchAccounts = async (search) => (await axios.get(url('/accounts'), { params: { search } })).data
export const getSystemCheck = async () => (await axios.get(url('/systemcheck'))).data

/** Verständliche Meldung des Servers, sonst der übergebene Text. */
export const errorMessage = (error, fallback) => error?.response?.data?.message || fallback
export const saveInboxes = async (inboxes) => (await axios.put(url('/settings/inboxes'), { inboxes })).data
export const getAccountFolders = async () => (await axios.get(url('/settings/folders'))).data

export const getInboxes = async () => (await axios.get(url('/sort/inboxes'))).data
export const getFiles = async (inbox) => (await axios.get(url('/sort/files'), { params: inbox === null ? {} : { inbox } })).data
export const getFileTags = async (id) => (await axios.get(url(`/sort/files/${id}/tags`))).data
export const getTags = async () => (await axios.get(url('/sort/tags'))).data
export const getFolders = async () => (await axios.get(url('/sort/folders'))).data
export const sortFile = async (id, data) => (await axios.post(url(`/sort/files/${id}`), data)).data
export const getHistory = async (before) => (await axios.get(url('/sort/history'), { params: before ? { before } : {} })).data
export const undoEntry = async (id, options) => (await axios.post(url(`/sort/history/${id}/undo`), options)).data
export const retryTags = async (id) => (await axios.post(url(`/sort/history/${id}/tags`))).data
export const contentUrl = (id) => url(`/sort/files/${id}/content`)

export const getUntagged = async (folder, recursive) => (await axios.get(url('/tagging/files'), { params: { folder, recursive: recursive ? 1 : 0 } })).data
export const tagFiles = async (files, tags, newTags) => (await axios.post(url('/tagging'), { files, tags, newTags })).data
export const untagFiles = async (files, tags) => (await axios.post(url('/tagging/undo'), { files, tags })).data
export const untaggedContentUrl = (id) => url(`/tagging/files/${id}/content`)

export const getBackup = async () => (await axios.get(url('/backup'))).data
export const saveBackupSettings = async (settings) => (await axios.put(url('/backup/settings'), settings)).data
export const prepareBackupPassword = async (password) => (await axios.post(url('/backup/password'), { password })).data.password
export const confirmBackupPassword = async (password) => (await axios.post(url('/backup/password/confirm'), { password })).data
export const renewCronKey = async () => (await axios.post(url('/backup/cronkey'))).data
export const sendTestAlert = async () => (await axios.post(url('/backup/test'))).data.issues
export const runBackup = async () => (await axios.post(url('/backup/run'))).data
export const verifyBackup = async (id) => (await axios.post(url(`/backup/${id}/verify`))).data
export const keepBackup = async (id, keep) => (await axios.put(url(`/backup/${id}/keep`), { keep })).data

export const getRestore = async () => (await axios.get(url('/restore'))).data
export const beginRestore = async (backup, password) => (await axios.post(url('/restore'), { backup, password }, confirmed)).data
export const stepRestore = async (password) => (await axios.post(url('/restore/step'), { password })).data
export const swapRestore = async () => (await axios.post(url('/restore/swap'), {}, confirmed)).data
export const undoRestore = async () => (await axios.post(url('/restore/undo'), {}, confirmed)).data
export const finishRestore = async () => (await axios.post(url('/restore/finish'), {}, confirmed)).data
export const cancelRestore = async () => (await axios.post(url('/restore/cancel'))).data
