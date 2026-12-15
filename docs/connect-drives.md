# Connecting Google Drive, OneDrive and Dropbox

aMount does not need a whole drive. In the mount form each of them is limited to one folder unless you choose otherwise.

| Drive | Way | What aMount sees | Good for |
|---|---|---|---|
| Google Drive | Share one folder | That folder, with what you add to it later | Copying files to the site |
| Google Drive | Let aMount make its own folder | Only the files aMount put there | Backups, sending files out |
| OneDrive | Connect, "Only its own folder" | `Apps/<app name>`, with what you add to it | Both directions |
| Dropbox | Connect, with an "App folder" app | `Apps/<app name>`, with what you add to it | Both directions |

Mounts saved before these choices existed keep working exactly as they were set up.

## For a manager

**Google Drive, to copy a folder to the site**

1. In aMount, press **Add mount** and choose Google Drive. The form shows an address like
   `name@project.iam.gserviceaccount.com`; press **Copy**.
2. In Google Drive, right-click the folder, choose **Share** and paste the address. "Viewer" is enough.
3. Right-click the folder again, choose **Share** and **Copy link**, and paste the link into the form.
4. Press **Test connection**, then **Save**.

Uploading into such a folder does not work: a service account has no storage of its own. The exception is a folder in a
shared drive of Google Workspace where it may add files. To send files to your own Drive, choose "Let aMount make its
own folder".

**OneDrive, Dropbox, or a folder of aMount's own on Google Drive**: press **Connect**, sign in and allow the access. You come
back to the form: press **Test connection**, then **Save**. Put the files to copy to the site into `Apps/<app name>`.

If the form says that this has not been set up, ask the site administrator.

## For an administrator, once per site

Open **Mounts -> Set up drives**. Everything entered there is stored encrypted and never shown again. The same can be given in
`core/custom/config/cms/settings/aMount.php` (`apps`) or in the environment, which wins over the page.

### Google: the address people share folders with

A service account is a robot of a Google Cloud project, not somebody's personal account. It opens only what was shared with it.

1. In [Google Cloud](https://console.cloud.google.com/), create a project (or take one) and enable the **Google Drive API**.
2. In **IAM & Admin -> Service Accounts**, create an account. It needs no role.
3. In its **Keys** tab, add a JSON key. Paste the contents of the file into aMount.
4. Choose who may use it:
   - **Administrators only** - the default.
   - **One manager** - only that manager. Add one account per manager to keep their folders apart.
   - **Every manager with aMount** - the least work. A manager who learns the link to a folder that a colleague shared
     with this address can connect that folder too.

Whoever holds the JSON key can read every folder shared with the account, so delete the file after pasting it.

### The "Connect" buttons

Register one app per provider with the redirect address shown on the page, `https://<your site>/amount/connect-return`. Google
and Microsoft accept `http` only for `localhost`.

- **Google**: an OAuth client of the type "Web application", with the Google Drive API enabled. aMount asks for `drive.file`
  only. Publish the app: while it is in "Testing", Google ends each connection after 7 days.
- **Microsoft**: an app registration with the platform "Web" and a client secret. Delegated permission
  `Files.ReadWrite.AppFolder`; add `Files.ReadWrite.All` only if managers may choose the whole OneDrive. The secret expires,
  so note the date.
- **Dropbox**: an app with the access type **App folder**. "Full Dropbox" opens everything and cannot be changed later. Enable
  `files.metadata.read`, `files.content.read` and `files.content.write` before anybody connects. A new app is limited to a
  small number of people until Dropbox approves it for production.

Entering another app later means that managers press **Connect again**; their mounts and rules stay.
