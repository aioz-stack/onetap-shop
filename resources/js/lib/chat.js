import axios from 'axios';

/**
 * Client for the chat endpoints (/chat/*). Inboxes: customer, shop, support, admin.
 */

export const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
export const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

/** How often an open thread asks for new messages, and how often badges refresh. */
export const THREAD_POLL_MS = 3000;
export const LIST_POLL_MS = 8000;
export const SUMMARY_POLL_MS = 8000;

/** Fired by "Chat with seller" buttons anywhere on the page to open the floating chat. */
export const OPEN_CHAT_EVENT = 'onetap:open-chat';

export function openChat(detail) {
  window.dispatchEvent(new CustomEvent(OPEN_CHAT_EVENT, { detail }));
}

export const chatApi = {
  summary: () => axios.get('/chat/summary').then((response) => response.data),
  inbox: (inbox, params) => axios.get(`/chat/inbox/${inbox}`, { params }).then((response) => response.data),
  conversation: (id, params) => axios.get(`/chat/conversations/${id}`, { params }).then((response) => response.data.data),
  startWithShop: (payload) => axios.post('/chat/shops', payload).then((response) => response.data.data),
  startSupport: (form) => axios.post('/chat/support', form).then((response) => response.data.data),
  send: (id, form) => axios.post(`/chat/conversations/${id}/messages`, form).then((response) => response.data.data),
  setStatus: (id, status) => axios.patch(`/chat/conversations/${id}/status`, { status }).then((response) => response.data.data),
};

/**
 * A readable message from a failed request.
 */
export function errorMessage(error, fallback = 'Something went wrong. Please try again.') {
  const response = error?.response;

  if (!response) {
    return 'You appear to be offline. We will keep trying.';
  }

  if (response.status === 419) {
    return 'Your session expired. Refresh the page to keep chatting.';
  }

  if (response.status === 429) {
    return 'You are sending messages too quickly. Wait a moment.';
  }

  const errors = response.data?.errors;

  if (errors) {
    return Object.values(errors).flat()[0] ?? fallback;
  }

  return response.data?.message || fallback;
}

export function validateImage(file) {
  if (!file) {
    return null;
  }

  if (!IMAGE_TYPES.includes(file.type)) {
    return 'Choose a JPG, PNG, WEBP or GIF photo.';
  }

  if (file.size > MAX_IMAGE_BYTES) {
    return 'Photos can be up to 5 MB.';
  }

  return null;
}

export function messageTime(value) {
  return value ? new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' }).format(new Date(value)) : '';
}

export function dayLabel(value) {
  const date = new Date(value);
  const today = new Date();
  const yesterday = new Date();
  yesterday.setDate(today.getDate() - 1);

  if (date.toDateString() === today.toDateString()) {
    return 'Today';
  }

  if (date.toDateString() === yesterday.toDateString()) {
    return 'Yesterday';
  }

  return new Intl.DateTimeFormat('en-PH', { weekday: 'short', month: 'short', day: 'numeric', year: date.getFullYear() === today.getFullYear() ? undefined : 'numeric' }).format(date);
}

/**
 * Short time for conversation lists: "3:41 PM" today, "Mon" this week, otherwise "Dec 2".
 */
export function listTime(value) {
  if (!value) {
    return '';
  }

  const date = new Date(value);
  const now = new Date();

  if (date.toDateString() === now.toDateString()) {
    return messageTime(value);
  }

  if (now - date < 6 * 24 * 3600 * 1000) {
    return new Intl.DateTimeFormat('en-PH', { weekday: 'short' }).format(date);
  }

  return new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric' }).format(date);
}

/**
 * sent → delivered → read, from the other side's watermarks.
 */
export function receiptOf(message, receipts) {
  if (!message.outgoing || !receipts) {
    return null;
  }

  if (message.id <= receipts.read_id) {
    return 'read';
  }

  return message.id <= receipts.delivered_id ? 'delivered' : 'sent';
}

/**
 * Settings for each inbox: who it talks to and how the floating button looks.
 */
export const INBOXES = {
  customer: { label: 'Chat with Seller', short: 'Chats', icon: 'chat', title: 'Chat with Sellers', empty: 'No chats yet', emptyHint: 'Open a product or shop and tap "Chat with seller" to ask a question.', searchHint: 'Search shops', page: '/account/chat' },
  shop: { label: 'Chat with Customer', short: 'Customers', icon: 'chat', title: 'Customer Chats', empty: 'No customer chats yet', emptyHint: 'Messages from shoppers will appear here.', searchHint: 'Search customers', page: '/seller/chat' },
  support: { label: 'Customer Service', short: 'Support', icon: 'headset', title: 'Onetap Support', empty: 'No support requests yet', emptyHint: 'Questions, problems or requests for help? Start a conversation with the Onetap admin team.', searchHint: 'Search requests', page: null, accent: true },
  admin: { label: 'Seller Support', short: 'Support', icon: 'headset', title: 'Seller Support Inbox', empty: 'No support requests', emptyHint: 'Sellers’ questions to the admin team appear here.', searchHint: 'Search shops or subjects', page: '/admin/support', accent: true },
};
