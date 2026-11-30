Specification - Simplest Wordpress Subscribe Email Notify Plugin  
   
Background  
I need a Wordpress (multiuser) plugin that allows users to subscribe to new posts. When a new post is published, the plugin uses a configurable external smtp server (with configurable credentials) and sends emails notifying subscribers that a new post has been published, along with a URL.  
Only site admins can alter basic parameters. They should be able to manually sign up users and cancel subscriptions.  
There should be a \*very\* basic templating system for sending the emails.  
The system must be robust and secure against cross-site scripting and other attacks.  
Subscribers should be able to alter or cancel their subscriptions. Confirmation of identity should happen by email, with a captcha-like system to ensure that bots don’t take over. I’m open to recommendations.  
Open rate and link click tracking would be useful.  
There are a number of systems that do this, eg Icegram Express, but they are expensive and overengineered as marketing systems.  
My plan is to ultimately open source this.  
The overall design focus should be simplicity. Honestly, those other systems irritate me to no end because they are really complicated. This plugin needs to do one thing well, and focus on that.  
   
