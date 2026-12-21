# WOB Studio: Meta App Review notes

App: **WOB Studio**, App ID `2360449574722438`, type Business, use case Other, Development mode, no Business Portfolio linked.
Source: reported by whoever created it. I could not read the app's settings (it sits under another Facebook account), so everything below marked **[check]** must be confirmed in the App Dashboard.

## 1. Set up before submitting

- [ ] **[check]** Add use cases: Facebook Login for Business, Instagram API (content publishing), Marketing API.
- [ ] **[check]** Valid OAuth redirect URIs:
  - `https://wob-platform.vercel.app/studio/accounts/callback`
  - `http://localhost:5174/studio/accounts/callback` (dev only, remove before going Live)
- [ ] Privacy policy URL, terms URL, data deletion URL (all required before Live).
- [ ] App icon, category, contact email.
- [ ] Business verification (needed for Advanced Access to most of the permissions below).
- [ ] Add the real testers (people who connect their pages while in Development mode).

## 2. Permissions and why we need each one

Each customer connects their own accounts. WOB Studio never uses one shared account for all customers.

| Permission | Why (plain words, paste in the review form) |
|---|---|
| `pages_show_list` | Show the customer the Facebook Pages they manage so they pick which one WOB Studio publishes to. |
| `pages_read_engagement` | Read the Page's posts and counts so the Results screen can show how the customer's posts performed. |
| `pages_manage_posts` | Publish the post the customer approved to their Page. Nothing is posted without a click. |
| `instagram_basic` | Read the customer's Instagram professional account name and picture to show which account is connected. |
| `instagram_content_publish` | Publish the post the customer approved to their Instagram account. |
| `instagram_manage_insights` | Read reach and engagement for the customer's own posts for the Results screen. |
| `ads_management` | Create the ad campaign the customer approved from a post, in their own ad account. It is created paused and only switched on after the customer clicks Approve and launch. |
| `ads_read` | Read spend, clicks and results of those campaigns for the customer's dashboard. |

Do not request `business_management` unless a real feature needs it. Asking for more than needed is the most common reason for rejection.

## 3. Screencast (one video per permission group, English UI, no cuts)

1. Customer opens Studio > Accounts and clicks Connect Meta. Show the Meta login and the permissions screen.
2. Back in WOB Studio, show the chosen Page and Instagram account listed as connected.
3. Create a post, approve it, publish it. Show it appearing on the Facebook Page and on Instagram.
4. Studio > Results: show the post's reach and engagement coming from Meta.
5. Studio > Promote a post, then Studio > Campaigns: show the request, click **Approve and launch**, show the paused campaign appear in Ads Manager and then turn on.
6. Show disconnecting the account and the data deletion link.

## 4. Review test instructions (for Meta's reviewer)

Provide a test login with a Page, an Instagram professional account linked to it, and an ad account. Write the exact click path from section 3. Say clearly that no content is posted and no money is spent without the customer's explicit approval click.

## 5. What is not finished in the product (fix before filming)

- The Studio connect screens for Facebook/Instagram (`studio-connect`) are still a placeholder, so steps 1 and 2 of the screencast cannot be filmed yet.
- The Meta ad launch is written but has not been tried against a real ad account.
- Meta Page picker is missing: the Page comes from a setting for now.
- Submit App Review only after all of the above works end to end in Development mode.
