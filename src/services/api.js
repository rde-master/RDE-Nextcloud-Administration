import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const url = (path) => generateUrl('/apps/rde_nextcloud_administration/api' + path)

export const getSettings = async () => (await axios.get(url('/settings'))).data
export const saveSettings = async (settings) => (await axios.put(url('/settings'), settings)).data
export const searchAccounts = async (search) => (await axios.get(url('/accounts'), { params: { search } })).data
export const getSystemCheck = async () => (await axios.get(url('/systemcheck'))).data

/** Verständliche Meldung des Servers, sonst der übergebene Text. */
export const errorMessage = (error, fallback) => error?.response?.data?.message || fallback
