export default {
  async email(message, env) {
    const res = await fetch(env.INGEST_URL, {
      method: "POST",
      redirect: "manual",
      headers: {
        "Authorization": `Bearer ${env.INGEST_SECRET}`,
        "X-Mail-From": message.from,
        "X-Mail-To": message.to,
        "Content-Type": "message/rfc822",
      },
      body: await new Response(message.raw).arrayBuffer(),
    });
    // No such mailbox: bounce it now.
    if (res.status === 404) return message.setReject("No such user");
    // Anything else: a temporary error, so the sender retries.
    if (!res.ok) throw new Error(`ingest failed: ${res.status}`);
  },
};
